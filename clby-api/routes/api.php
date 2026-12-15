<?php

use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\GymRequestController;
use App\Http\Controllers\SaasPlanController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\ClientLogoController;
use App\Http\Controllers\AccessController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AnnouncementAdminController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceOfflineController;
use App\Http\Controllers\BillingReminderController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BranchQrController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\ClassTypeController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\ContractTermsController;
use App\Http\Controllers\GymController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MembershipPlanController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\PaymentConfigController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\RecurringExpenseController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymobController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\PlanPromotionController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\PromoCodeController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\QrTokenController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServicePackageController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SessionTransferController;
use App\Http\Controllers\CoachController;
use App\Http\Controllers\SpecialistScanController;
use App\Http\Controllers\ServiceAttendanceController;
use App\Http\Controllers\ServiceLogController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\TrainerController;
use App\Http\Controllers\Sales\SalesActivityController;
use App\Http\Controllers\Sales\SalesAppointmentController;
use App\Http\Controllers\Sales\SalesIntakeController;
use App\Http\Controllers\Sales\SalesLeadController;
use App\Http\Controllers\Sales\SalesOfferController;
use App\Http\Controllers\Sales\SalesReportController;
use App\Http\Controllers\Sales\SalesSettingsController;
use App\Http\Controllers\Sales\SalesSourceController;
use App\Http\Controllers\Sales\SalesTaskController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CLBY API Routes
|--------------------------------------------------------------------------
*/

// Health check
Route::get('/health', function () {
    try {
        DB::select('SELECT 1');
        return response()->json([
            'status' => 'ok',
            'timestamp' => now()->toISOString(),
        ]);
    } catch (\Exception $e) {
        return response()->json(['status' => 'error'], 503);
    }
});

// Public routes (no auth)
Route::get('/gyms', [GymController::class, 'listPublic']);
Route::get('/gyms/{id}', [GymController::class, 'showPublic']);
Route::post('/leads', [LeadController::class, 'store']);
// Gym self-onboarding (clbyapp.com/register). Creates a *pending* request
// only — nothing is provisioned until a super-admin approves it.
Route::post('/gym-requests', [GymRequestController::class, 'store'])->middleware('throttle:gym-requests');
// Landing-page client-logo carousel (read-only, managed from super-admin).
Route::get('/client-logos', [ClientLogoController::class, 'listPublic']);
// Gym sales-pipeline intake (website forms / ad platforms) — per-gym token auth.
Route::post('/sales/intake', [SalesIntakeController::class, 'store'])->middleware('throttle:60,1');
Route::post('/paymob/webhook', [PaymobController::class, 'webhook'])
    ->middleware('throttle:120,1')
    ->name('paymob.webhook');

// Auth routes — no auth required, strict rate limit
Route::prefix('auth')->middleware('throttle:auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
    Route::post('/verify-email', [AuthController::class, 'verifyEmail']);
    Route::post('/resend-verification-public', [AuthController::class, 'resendVerificationPublic']);
});

// ─── Member-accessible routes (any authenticated user) ──────────────────────
//
// Two nested groups:
//   1. Always-on (auth + gym_id only): profile + auth flows, so a freshly
//      registered (unverified) user can fetch /me and call resend-verification
//      to recover. These are intentionally NOT gated on email verification.
//   2. Verified-member group (auth + gym_id + verified_member): every endpoint
//      that exposes tenant data or modifies state. Closes the
//      register-token-bypass disclosed 2026-05-12 — without this, a register-
//      issued Sanctum token could read the gym's full content/schedule/etc.
//      before the user confirmed their email.
//
// `verified_member` middleware bypasses for admin/staff/trainer/super_admin
// roles (see RequireVerifiedEmail), so admin Next.js calls are unaffected.
//
// This first group intentionally OMITS RequireGymId so users who self-
// registered (gym_id = NULL until an admin invites them) can still fetch
// their own profile + resend the verification email. Without that exemption
// the mobile would have no way to render the post-register state.
Route::middleware(['auth:sanctum', \App\Http\Middleware\LogActivityMiddleware::class])->group(function () {
    // Auth — must stay reachable to unverified / unaffiliated users
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerificationEmail']);

    // Profile (own) — must stay reachable so the mobile can render the
    // "verify your email" / "ask staff to add you" screen after register.
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/me', [AuthController::class, 'updateProfile']);
});

Route::middleware(['auth:sanctum', \App\Http\Middleware\RequireGymId::class, 'verified_member', \App\Http\Middleware\LogActivityMiddleware::class])->group(function () {

    // Contract Terms & Conditions — read paths.
    // Reachable by ordinary members (mobile Profile + Invoice entry
    // points) as well as admins. Both are gym-scoped server-side:
    // /contract-terms uses the caller's own gym, and the invoice
    // variant uses the gym that issued the invoice, with ownership
    // enforced inside the controller.
    Route::get('/contract-terms', [ContractTermsController::class, 'show']);
    Route::get('/payments/{id}/contract-terms', [ContractTermsController::class, 'forInvoice']);
    // Bucket-aware membership summary (unified card + per-bucket detail)
    Route::get('/me/membership-summary', [MembershipController::class, 'mySummary']);

    // Sessions (read-only for members — browse schedule)
    Route::get('/sessions', [SessionController::class, 'index']);
    Route::post('/sessions/consume', [SessionController::class, 'consume']);
    Route::post('/sessions/checkin', [SessionController::class, 'checkinGeneric']);

    // Bookings (own bookings)
    Route::get('/bookings', [BookingController::class, 'myBookings']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::delete('/bookings/{id}', [BookingController::class, 'destroy']);

    // Payments (own)
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::get('/payments/{id}', [PaymentController::class, 'show']);

    // Memberships (own purchase)
    Route::post('/memberships/purchase', [MembershipController::class, 'purchase']);
    Route::post('/memberships/purchase-package', [MembershipController::class, 'purchaseServicePackage']);
    Route::post('/memberships/{id}/freeze', [MembershipController::class, 'freeze']);
    Route::post('/memberships/{id}/unfreeze', [MembershipController::class, 'unfreeze']);
    Route::get('/memberships/{id}/freeze-logs', [MembershipController::class, 'freezeLogs']);

    // Read-only data (browse gym content)
    Route::get('/classes', [ClassController::class, 'index']);
    Route::get('/plans', [MembershipPlanController::class, 'index']);
    Route::get('/branches', [BranchController::class, 'index']);
    Route::get('/studios', [StudioController::class, 'index']);
    Route::get('/trainers', [TrainerController::class, 'index']);
    Route::get('/trainers/{id}/reviews', [TrainerController::class, 'reviews']);
    Route::get('/service-packages', [ServicePackageController::class, 'index']);
    Route::get('/offers', [OfferController::class, 'index']);
    Route::get('/offers/{id}', [OfferController::class, 'show']);
    Route::get('/programs', [ProgramController::class, 'index']);
    Route::get('/programs/{id}', [ProgramController::class, 'show']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/content/{type}', [ContentController::class, 'index']);
    Route::get('/schedule/settings', [ScheduleController::class, 'settings']);
    Route::get('/dashboard/capacity', [DashboardController::class, 'capacity']);
    Route::get('/promo-codes', [PromoCodeController::class, 'index']);
    Route::post('/promo-codes/validate', [PromoCodeController::class, 'validate']);
    Route::get('/reviews', [ReviewController::class, 'index']);
    Route::post('/ratings', [ReviewController::class, 'store']);

    // QR / Access
    Route::post('/qr-token/generate', [QrTokenController::class, 'generate']);
    Route::post('/qr-token/verify', [QrTokenController::class, 'verify']);
    Route::post('/access/qr/validate', [AccessController::class, 'validateQr']);
    Route::post('/access/branch', [AccessController::class, 'validateBranch']);
    Route::post('/access/studio', [AccessController::class, 'validateStudio']);
    Route::post('/attendance/qr', [AttendanceController::class, 'logByQr']);

    // Offline attendance (docs/offline-attendance/CONTRACT.md). Members,
    // staff and coaches all sync through one endpoint, so permission is
    // checked per event / per role inside the controller, not by route.
    Route::post('/attendance/sync', [AttendanceOfflineController::class, 'sync'])->middleware('throttle:attendance-sync');
    Route::get('/attendance/offline/status', [AttendanceOfflineController::class, 'status']);
    Route::get('/attendance/offline/bootstrap', [AttendanceOfflineController::class, 'bootstrap']);
    Route::get('/attendance/offline/me', [AttendanceOfflineController::class, 'me']);

    // Specialist QR — member scans a specialist's static code to decrement
    // their own session pack with that specialist (mirror of the coach
    // decrement, initiated member-side). throttle guards against a held
    // scanner spamming the endpoint; the 30-min guard in the controller
    // protects against double-decrement.
    Route::post('/specialists/scan', [SpecialistScanController::class, 'scan'])->middleware('throttle:60,1');

    // Paymob (mobile payment flow)
    Route::post('/paymob/intention', [PaymobController::class, 'intention']);

    // Store (member browse; purchase = /paymob/intention item_type=product)
    Route::get('/store/products', [ProductController::class, 'storeIndex']);

    // Events (member) — free events register here; paid events go through
    // /paymob/intention item_type=event and are confirmed by the webhook.
    Route::get('/events', [EventController::class, 'published']);
    Route::post('/events/{id}/register', [EventController::class, 'register']);
    Route::get('/me/event-registrations', [EventController::class, 'myRegistrations']);
    Route::post('/event-registrations/{id}/cancel', [EventController::class, 'cancelRegistration']);

    // Member details (own — scoped by gym_member_id in query)
    Route::get('/members', [MemberController::class, 'index']);
    Route::delete('/members/account', [MemberController::class, 'deleteAccount']);

    // Session transfers (member-initiated share) — MUST be above /members/{id}
    Route::get('/members/lookup', [SessionTransferController::class, 'lookup'])->middleware('throttle:120,1');
    Route::post('/members/session-transfers', [SessionTransferController::class, 'store'])->middleware('throttle:60,1');
    Route::get('/members/me/transfers', [SessionTransferController::class, 'mine']);
    Route::get('/members/me/grants', [MembershipController::class, 'myGrants']);

    Route::get('/members/{id}', [MemberController::class, 'show']);
    Route::get('/members/{id}/services', [MemberController::class, 'services']);

    // Attendance (self — controller auto-scopes to caller for members)
    Route::get('/attendance', [AttendanceController::class, 'index']);

    // Invitations (own)
    Route::post('/invitations', [InvitationController::class, 'store']);
    Route::post('/invitations/activate', [InvitationController::class, 'activate']);
    Route::get('/invitations/my-pass', [InvitationController::class, 'myPass']);

    // File upload (own avatar etc)
    Route::post('/files/upload', [FileController::class, 'upload']);

    // Search
    Route::get('/search', [SearchController::class, 'search']);
});

// ─── Coach mobile app (specialists — role=trainer with a trainer_profiles row) ──
// Separate from the admin group because RequireAdminRole accepts staff +
// gym_admin too, while the coach app should only let specialists in. The
// `coach` middleware gates on role='trainer' AND resolves the
// trainer_profile_id once for downstream controllers.
Route::middleware(['auth:sanctum', \App\Http\Middleware\RequireGymId::class, 'coach', \App\Http\Middleware\LogActivityMiddleware::class])->group(function () {
    Route::get('/coach/me',                                  [CoachController::class, 'me']);
    // The coach's one fixed signed QR v2 (PHASE3 Amendment 2 §C).
    Route::get('/coach/qr',                                  [CoachController::class, 'qr']);
    Route::get('/coach/roster',                              [CoachController::class, 'roster']);
    Route::post('/coach/sessions/decrement',                 [CoachController::class, 'decrement']);
    Route::get('/coach/today',                               [CoachController::class, 'today']);
    Route::get('/coach/assignments/{assignmentId}/history',  [CoachController::class, 'assignmentHistory']);
    Route::patch('/coach/sessions/{logId}',                  [CoachController::class, 'updateNote']);
});

// ─── Admin-only routes (gym_admin, staff, trainer) ───────────────────────────
Route::middleware(['auth:sanctum', \App\Http\Middleware\RequireGymId::class, \App\Http\Middleware\RequireAdminRole::class, \App\Http\Middleware\LogActivityMiddleware::class])->group(function () {
    // Dashboard (view-only, no permission needed beyond admin role)
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

    // Member management
    Route::post('/members', [MemberController::class, 'store'])->middleware('permission:members,create');
    Route::patch('/members/{id}', [MemberController::class, 'update'])->middleware('permission:members,edit');
    Route::delete('/members/{id}', [MemberController::class, 'destroy'])->middleware('permission:members,delete');
    Route::post('/members/register', [MemberController::class, 'register'])->middleware('permission:members,create');
    Route::post('/members/{id}/verify-email', [MemberController::class, 'verifyEmail'])->middleware('permission:members,edit');
    Route::post('/members/{id}/photo', [MemberController::class, 'uploadPhoto'])->middleware('permission:members,edit');
    Route::delete('/members/{id}/photo', [MemberController::class, 'deletePhoto'])->middleware('permission:members,edit');

    // Aggregated memberships list — powers the Memberships sub-tab.
    Route::get('/memberships', [MembershipController::class, 'index'])->middleware('permission:members,view');
    // Members export (Members list + Memberships tab). Same data and filters
    // as the list endpoints above, but behind the super-admin "Allow Members
    // Export" switch so the dashboard's export paths can be turned off per
    // gym without touching normal member management.
    // Slim all-members list for pickers (attendance, payments, bookings).
    Route::get('/member-picker', [MemberController::class, 'picker'])->middleware('permission:members|attendance|payments|classes,view');
    Route::get('/exports/members', [MemberController::class, 'index'])->middleware(['permission:members,view', 'members_export']);
    Route::get('/exports/memberships', [MembershipController::class, 'index'])->middleware(['permission:members,view', 'members_export']);

    // Membership management (admin)
    Route::post('/memberships/assign', [MembershipController::class, 'assign'])->middleware('permission:members,create');
    Route::post('/memberships/extend', [MembershipController::class, 'extend'])->middleware('permission:members,edit');
    Route::post('/memberships/add-sessions', [MembershipController::class, 'addSessions'])->middleware('permission:members,edit');
    Route::patch('/memberships/{id}', [MembershipController::class, 'updateMembership'])->middleware('permission:members,edit');
    Route::post('/members/{id}/membership/detach', [MembershipController::class, 'detach'])->middleware('permission:members,edit');
    Route::post('/members/{id}/transfer', [MembershipController::class, 'transfer'])->middleware('permission:members,edit');
    Route::post('/members/{id}/services', [MemberController::class, 'assignService'])->middleware('permission:members,edit');

    // Admin: view a specific member's session-transfer history (sent + received)
    Route::get('/members/{id}/session-transfers', [SessionTransferController::class, 'forMember'])->middleware('permission:members,view');
    // Admin: view a specific member's session-grant history (admin-added sessions)
    Route::get('/members/{id}/session-grants', [MembershipController::class, 'sessionGrants'])->middleware('permission:members,view');

    // Classes management
    Route::post('/classes', [ClassController::class, 'store'])->middleware('permission:classes,create');
    Route::put('/classes/{id}', [ClassController::class, 'update'])->middleware('permission:classes,edit');
    Route::delete('/classes/{id}', [ClassController::class, 'destroy'])->middleware('permission:classes,delete');
    Route::post('/classes/image', [ClassController::class, 'uploadImage'])->middleware('permission:classes,edit');

    // Class Types
    Route::get('/class-types', [ClassTypeController::class, 'index']);
    Route::post('/class-types', [ClassTypeController::class, 'store'])->middleware('permission:classes,create');
    Route::delete('/class-types/{id}', [ClassTypeController::class, 'destroy'])->middleware('permission:classes,delete');

    // Session management
    Route::post('/sessions', [SessionController::class, 'store'])->middleware('permission:classes,create');
    Route::post('/sessions/recurring', [SessionController::class, 'createRecurring'])->middleware('permission:classes,create');
    Route::post('/sessions/copy-to-next-month', [SessionController::class, 'copyToNextMonth'])->middleware('permission:classes,create');
    Route::put('/sessions/{id}', [SessionController::class, 'update'])->middleware('permission:classes,edit');
    Route::post('/sessions/{id}/cancel', [SessionController::class, 'cancel'])->middleware('permission:classes,edit');
    Route::post('/sessions/{id}/checkin', [SessionController::class, 'checkin'])->middleware('permission:classes|attendance,edit');
    Route::post('/sessions/recurring/{id}/stop', [SessionController::class, 'stopRecurring'])->middleware('permission:classes,edit');
    Route::get('/sessions/logs', [SessionController::class, 'sessionLogs'])->middleware('permission:attendance,view');
    Route::get('/sessions/members', [SessionController::class, 'sessionMembers'])->middleware('permission:members|attendance,view');

    // Booking management
    Route::get('/sessions/{sessionId}/bookings', [BookingController::class, 'index'])->middleware('permission:classes|attendance,view');
    Route::get('/sessions/{sessionId}/bookings/detail', [BookingController::class, 'detail'])->middleware('permission:classes|attendance,view');
    Route::put('/bookings/{id}/status', [BookingController::class, 'updateStatus'])->middleware('permission:classes|attendance,edit');

    // Payment management
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('permission:payments,create');
    // Products + events the Record Payment modal can sell (per-member event eligibility).
    Route::get('/payment-catalog', [PaymentController::class, 'catalog'])->middleware('permission:payments,create');
    Route::put('/payments/{id}', [PaymentController::class, 'update'])->middleware('permission:payments,edit');
    Route::delete('/payments/{id}', [PaymentController::class, 'destroy'])->middleware('permission:payments,delete');
    Route::post('/payments/{id}/stamp-txn', [PaymentController::class, 'stampTransaction'])->middleware('permission:payments,edit');
    Route::post('/payments/{id}/send-invoice', [PaymentController::class, 'sendInvoice'])->middleware('permission:payments,view');

    // Expenses + financial summary (Payments → Financial Overview).
    // Static paths before {id} so they aren't swallowed by it.
    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('permission:payments,view');
    Route::get('/expenses/summary', [ExpenseController::class, 'summary'])->middleware('permission:payments,view');
    Route::get('/expenses/export', [ExpenseController::class, 'export'])->middleware('permission:payments,view');
    // Recurring expense schedules (occurrences are /expenses rows).
    Route::get('/expenses/upcoming', [RecurringExpenseController::class, 'upcoming'])->middleware('permission:payments,view');
    Route::get('/expenses/recurring', [RecurringExpenseController::class, 'index'])->middleware('permission:payments,view');
    Route::get('/expenses/recurring/{id}', [RecurringExpenseController::class, 'show'])->middleware('permission:payments,view');
    Route::post('/expenses/recurring', [RecurringExpenseController::class, 'store'])->middleware('permission:payments,create');
    Route::put('/expenses/recurring/{id}', [RecurringExpenseController::class, 'update'])->middleware('permission:payments,edit');
    Route::post('/expenses/recurring/{id}/pause', [RecurringExpenseController::class, 'pause'])->middleware('permission:payments,edit');
    Route::post('/expenses/recurring/{id}/resume', [RecurringExpenseController::class, 'resume'])->middleware('permission:payments,edit');
    Route::post('/expenses/recurring/{id}/end', [RecurringExpenseController::class, 'end'])->middleware('permission:payments,delete');
    Route::put('/expenses/recurring/{id}/occurrences/{date}', [RecurringExpenseController::class, 'editOccurrence'])->middleware('permission:payments,edit');
    Route::post('/expenses/recurring/{id}/occurrences/{date}/skip', [RecurringExpenseController::class, 'skipOccurrence'])->middleware('permission:payments,delete');
    Route::get('/expenses/{id}', [ExpenseController::class, 'show'])->middleware('permission:payments,view');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('permission:payments,create');
    Route::put('/expenses/{id}', [ExpenseController::class, 'update'])->middleware('permission:payments,edit');
    Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy'])->middleware('permission:payments,delete');

    // Payment Config (settings-level, requires settings permission)
    Route::get('/payment-config/credentials', [PaymentConfigController::class, 'credentials'])->middleware('permission:settings,view');
    Route::get('/payment-config/status', [PaymentConfigController::class, 'status'])->middleware('permission:settings,view');
    Route::post('/payment-config', [PaymentConfigController::class, 'upsert'])->middleware('permission:settings,edit');

    // Attendance management
    Route::post('/attendance', [AttendanceController::class, 'store'])->middleware('permission:attendance,create');
    // Offline attendance review (PHASE2-CONTRACT): synced events, read-only.
    Route::get('/attendance/offline/events', [AttendanceOfflineController::class, 'events'])->middleware('permission:attendance,view');

    // Access management
    Route::post('/access/qr/regenerate', [AccessController::class, 'regenerateQr'])->middleware('permission:settings,edit');

    // Promo management
    Route::post('/promo-codes', [PromoCodeController::class, 'store'])->middleware('permission:promotions,create');
    Route::get('/promo-codes/{id}/redemptions', [PromoCodeController::class, 'redemptions'])->middleware('permission:promotions,view');
    Route::put('/promo-codes/{id}', [PromoCodeController::class, 'update'])->middleware('permission:promotions,edit');
    Route::delete('/promo-codes/{id}', [PromoCodeController::class, 'destroy'])->middleware('permission:promotions,delete');

    // Plan Promotions
    Route::get('/plan-promotions', [PlanPromotionController::class, 'index']);
    Route::post('/plan-promotions', [PlanPromotionController::class, 'store'])->middleware('permission:promotions,create');
    Route::put('/plan-promotions/{id}', [PlanPromotionController::class, 'update'])->middleware('permission:promotions,edit');
    Route::delete('/plan-promotions/{id}', [PlanPromotionController::class, 'destroy'])->middleware('permission:promotions,delete');

    // Schedule management
    Route::post('/schedule/publish', [ScheduleController::class, 'publish'])->middleware('permission:classes,edit');
    Route::post('/schedule/unpublish', [ScheduleController::class, 'unpublish'])->middleware('permission:classes,edit');

    // Paymob admin
    Route::post('/paymob/refund', [PaymobController::class, 'refund'])->middleware('permission:payments,delete');

    // Store catalog (admin) + front-desk sale
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:store,view');
    Route::post('/products', [ProductController::class, 'store'])->middleware('permission:store,create');
    Route::post('/products/image', [ProductController::class, 'uploadImage'])->middleware('permission:store,edit');
    Route::patch('/products/{id}', [ProductController::class, 'update'])->middleware('permission:store,edit');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('permission:store,delete');
    Route::post('/products/{id}/sell', [ProductController::class, 'sell'])->middleware('permission:payments,create');

    // Events (admin)
    Route::get('/admin/events', [EventController::class, 'index'])->middleware('permission:events,view');
    Route::post('/admin/events', [EventController::class, 'store'])->middleware('permission:events,create');
    Route::post('/admin/events/image', [EventController::class, 'uploadImage'])->middleware('permission:events,edit');
    Route::put('/admin/events/{id}', [EventController::class, 'update'])->middleware('permission:events,edit');
    Route::delete('/admin/events/{id}', [EventController::class, 'destroy'])->middleware('permission:events,delete');
    Route::get('/admin/events/{id}/registrations', [EventController::class, 'registrations'])->middleware('permission:events,view');
    Route::post('/admin/event-registrations/{id}/attended', [EventController::class, 'markAttended'])->middleware('permission:events,edit');
    Route::post('/admin/event-registrations/{id}/mark-paid', [EventController::class, 'markRegistrationPaid'])->middleware('permission:payments,create');

    // File management (general utility, no specific module permission)
    Route::post('/files/url', [FileController::class, 'url']);
    Route::delete('/files', [FileController::class, 'destroy']);

    // Gym Settings
    Route::get('/settings', [GymController::class, 'show']);
    Route::patch('/settings', [GymController::class, 'update'])->middleware('permission:settings,edit');
    Route::post('/settings/logo', [GymController::class, 'uploadLogo'])->middleware('permission:settings,edit');

    // Contract Terms & Conditions writes (admin). Reads live in the
    // member-facing group above so the mobile app can reach them.
    Route::put('/contract-terms', [ContractTermsController::class, 'update'])->middleware('permission:settings,edit');
    Route::get('/contract-terms/history', [ContractTermsController::class, 'history'])->middleware('permission:settings,view');

    // Staff management
    // GET /staff and GET /staff/roles are needed for permission resolution (no permission guard)
    Route::get('/staff', [StaffController::class, 'index']);
    Route::get('/staff/roles', [StaffController::class, 'roles']);
    Route::post('/staff', [StaffController::class, 'store'])->middleware('permission:staff,create');
    Route::get('/staff/overview', [StaffController::class, 'overview'])->middleware('permission:staff,view');
    Route::get('/staff/activity', [StaffController::class, 'activity'])->middleware('permission:staff,view');
    Route::post('/staff/{id}/reset-password', [StaffController::class, 'resetPassword'])->middleware('permission:staff,edit');
    Route::patch('/staff/{id}', [StaffController::class, 'update'])->middleware('permission:staff,edit');
    Route::delete('/staff/{id}', [StaffController::class, 'destroy'])->middleware('permission:staff,delete');
    Route::post('/staff/roles', [StaffController::class, 'storeRole'])->middleware('permission:staff,create');
    Route::patch('/staff/roles/{id}', [StaffController::class, 'updateRole'])->middleware('permission:staff,edit');
    Route::delete('/staff/roles/{id}', [StaffController::class, 'destroyRole'])->middleware('permission:staff,delete');

    // Services Log — admin view of every coach-logged session in the
    // gym, used by the Services → Services Log tab. Read-only.
    Route::get('/service-logs',        [ServiceLogController::class, 'index'])->middleware('permission:attendance,view');
    Route::get('/service-logs/export', [ServiceLogController::class, 'export'])->middleware('permission:attendance,view');

    // Services Attendance — admin-recorded attendance for session-based
    // services (PT / nutrition / physio / any future session package).
    // An 'attended' record deducts one session and writes the paired
    // service_session_logs row, so it surfaces in Services → Service Logs
    // in the existing format. See ServiceAttendanceController.
    Route::get('/service-attendance',                    [ServiceAttendanceController::class, 'index'])->middleware('permission:attendance,view');
    Route::get('/service-attendance/assignments',        [ServiceAttendanceController::class, 'assignments'])->middleware('permission:attendance,view');
    Route::get('/service-attendance/service-types',      [ServiceAttendanceController::class, 'serviceTypes'])->middleware('permission:attendance,view');
    Route::get('/service-attendance/members',            [ServiceAttendanceController::class, 'members'])->middleware('permission:attendance,view');
    Route::get('/service-attendance/specialists',        [ServiceAttendanceController::class, 'specialists'])->middleware('permission:attendance,view');
    Route::post('/service-attendance',                   [ServiceAttendanceController::class, 'store'])->middleware('permission:attendance,create');
    Route::post('/service-attendance/{id}/reverse',      [ServiceAttendanceController::class, 'reverse'])->middleware('permission:attendance,edit');

    // Trainer / Specialist management. The same endpoints handle the
    // simple trainer_profile case and the coach-app login case —
    // POST /trainers + PATCH /trainers/{id} both accept optional
    // `password` + `username`; when provided, they also provision /
    // update the linked profiles + auth.users rows.
    Route::post('/trainers', [TrainerController::class, 'store'])->middleware('permission:classes,create');
    Route::patch('/trainers/{id}', [TrainerController::class, 'update'])->middleware('permission:classes,edit');
    Route::get('/trainers/{id}/sessions', [TrainerController::class, 'sessions']);
    Route::post('/trainers/photo', [TrainerController::class, 'uploadPhoto'])->middleware('permission:classes,edit');

    // Branch management
    Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:settings,create');
    Route::get('/branches/{id}/qr-token', [BranchController::class, 'getQrToken'])->middleware('permission:settings|attendance,view');
    // Signed branch QR v2 (PHASE3-CONTRACT §3): the branch's one fixed poster QR.
    Route::get('/branches/{id}/qr', [BranchQrController::class, 'show'])->middleware('permission:attendance,view');
    Route::post('/branches/{id}/upload-image', [BranchController::class, 'uploadImage'])->middleware('permission:settings,edit');
    Route::patch('/branches/{id}', [BranchController::class, 'update'])->middleware('permission:settings,edit');
    Route::delete('/branches/{id}', [BranchController::class, 'destroy'])->middleware('permission:settings,delete');

    // Studio management
    Route::post('/studios', [StudioController::class, 'store'])->middleware('permission:settings,create');
    Route::get('/studios/{id}', [StudioController::class, 'show']);
    Route::patch('/studios/{id}', [StudioController::class, 'update'])->middleware('permission:settings,edit');
    Route::delete('/studios/{id}', [StudioController::class, 'destroy'])->middleware('permission:settings,delete');

    // Plan management
    Route::post('/plans', [MembershipPlanController::class, 'store'])->middleware('permission:plans,create');
    Route::patch('/plans/{id}', [MembershipPlanController::class, 'update'])->middleware('permission:plans,edit');
    Route::delete('/plans/{id}', [MembershipPlanController::class, 'destroy'])->middleware('permission:plans,delete');

    // Service Package management
    Route::post('/service-packages', [ServicePackageController::class, 'store'])->middleware('permission:classes,create');
    Route::patch('/service-packages/{id}', [ServicePackageController::class, 'update'])->middleware('permission:classes,edit');
    Route::delete('/service-packages/{id}', [ServicePackageController::class, 'destroy'])->middleware('permission:classes,delete');

    // Content management
    Route::post('/content/{type}', [ContentController::class, 'store'])->middleware('permission:content,create');
    Route::post('/content/{type}/{id}/image', [ContentController::class, 'replaceImage'])->middleware('permission:content,edit');
    Route::patch('/content/{type}/{id}', [ContentController::class, 'update'])->middleware('permission:content,edit');
    Route::delete('/content/{type}/{id}', [ContentController::class, 'destroy'])->middleware('permission:content,delete');

    // Offer management
    Route::post('/offers', [OfferController::class, 'store'])->middleware('permission:promotions,create');
    Route::patch('/offers/{id}', [OfferController::class, 'update'])->middleware('permission:promotions,edit');
    Route::delete('/offers/{id}', [OfferController::class, 'destroy'])->middleware('permission:promotions,delete');

    // Program management
    Route::post('/programs', [ProgramController::class, 'store'])->middleware('permission:classes,create');
    Route::patch('/programs/{id}', [ProgramController::class, 'update'])->middleware('permission:classes,edit');
    Route::delete('/programs/{id}', [ProgramController::class, 'destroy'])->middleware('permission:classes,delete');

    // Notification management
    Route::post('/notifications', [NotificationController::class, 'store'])->middleware('permission:content,create');
    Route::patch('/notifications/{id}', [NotificationController::class, 'update'])->middleware('permission:content,edit');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->middleware('permission:content,delete');

    // Invitation management (admin)
    // ── Sales & Leads pipeline ──────────────────────────────────────
    // Row-level scoping (rep vs manager vs admin) lives in SalesAccess;
    // the permission middleware only gates module entry.
    Route::get('/sales/leads', [SalesLeadController::class, 'index'])->middleware('permission:sales,view');
    Route::post('/sales/leads', [SalesLeadController::class, 'store'])->middleware('permission:sales,create');
    Route::get('/sales/leads/{id}', [SalesLeadController::class, 'show'])->middleware('permission:sales,view');
    Route::patch('/sales/leads/{id}', [SalesLeadController::class, 'update'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/claim', [SalesLeadController::class, 'claim'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/assign', [SalesLeadController::class, 'assign'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/transition', [SalesLeadController::class, 'transition'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/lost', [SalesLeadController::class, 'markLost'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/reopen', [SalesLeadController::class, 'reopen'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/convert', [SalesLeadController::class, 'convert'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/activities', [SalesActivityController::class, 'store'])->middleware('permission:sales,create');
    Route::post('/sales/leads/{id}/appointments', [SalesAppointmentController::class, 'store'])->middleware('permission:sales,create');
    Route::post('/sales/leads/{id}/offers', [SalesOfferController::class, 'store'])->middleware('permission:sales,create');
    Route::patch('/sales/leads/{id}/offers/{offerId}', [SalesOfferController::class, 'updateStatus'])->middleware('permission:sales,edit');
    Route::post('/sales/leads/{id}/objections', [SalesOfferController::class, 'storeObjection'])->middleware('permission:sales,create');
    Route::get('/sales/appointments', [SalesAppointmentController::class, 'index'])->middleware('permission:sales,view');
    Route::patch('/sales/appointments/{id}/status', [SalesAppointmentController::class, 'updateStatus'])->middleware('permission:sales,edit');
    Route::get('/sales/tasks', [SalesTaskController::class, 'index'])->middleware('permission:sales,view');
    Route::patch('/sales/tasks/{id}', [SalesTaskController::class, 'complete'])->middleware('permission:sales,edit');
    Route::get('/sales/sources', [SalesSourceController::class, 'index'])->middleware('permission:sales,view');
    Route::post('/sales/sources', [SalesSourceController::class, 'store'])->middleware('permission:sales,create');
    Route::patch('/sales/sources/{id}', [SalesSourceController::class, 'update'])->middleware('permission:sales,edit');
    Route::get('/sales/settings', [SalesSettingsController::class, 'show'])->middleware('permission:sales,view');
    Route::patch('/sales/settings', [SalesSettingsController::class, 'update'])->middleware('permission:sales,edit');
    Route::post('/sales/settings/rotate-intake-token', [SalesSettingsController::class, 'rotateIntakeToken'])->middleware('permission:sales,edit');
    Route::get('/sales/context', [SalesReportController::class, 'context'])->middleware('permission:sales,view');
    Route::get('/sales/reports/funnel', [SalesReportController::class, 'funnel'])->middleware('permission:sales,view');
    Route::get('/sales/reports/leaderboard', [SalesReportController::class, 'leaderboard'])->middleware('permission:sales,view');
    Route::get('/sales/reports/sources', [SalesReportController::class, 'sources'])->middleware('permission:sales,view');
    Route::get('/sales/team', [SalesSettingsController::class, 'team'])->middleware('permission:sales,view');
    Route::patch('/sales/team/{staffId}', [SalesSettingsController::class, 'updateTeamMember'])->middleware('permission:sales,edit');

    Route::get('/invitations', [InvitationController::class, 'index'])->middleware('permission:invitations,view');
    Route::post('/invitations/redeem', [InvitationController::class, 'redeem'])->middleware('permission:attendance,create');
    Route::patch('/invitations/{id}/invalidate', [InvitationController::class, 'invalidate'])->middleware('permission:invitations,edit');

    // Analytics
    Route::get('/analytics/all', [AnalyticsController::class, 'all'])->middleware(['permission:members,view', 'throttle:30,1']);
    Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard'])->middleware(['permission:members,view', 'throttle:30,1']);

    // Push notifications (test send) — content,create matches the
    // gym-announcement create permission since this is operationally
    // the same blast-to-members capability.
    Route::post('/push/test', [PushController::class, 'test'])->middleware('permission:content,create');

    // ─── "What's New" product announcements (read side) ──────────────────
    // Platform updates authored by super-admins. No permission middleware:
    // every dashboard user sees the product updates for their gym, the
    // same way every user sees the theme toggle. Targeting and isolation
    // are enforced inside the controller via Announcement::forGym().
    Route::get('/announcements', [AnnouncementController::class, 'index']);
    Route::get('/announcements/unread-count', [AnnouncementController::class, 'unreadCount']);
    Route::get('/announcements/popup', [AnnouncementController::class, 'popup']);
    Route::get('/announcements/{id}', [AnnouncementController::class, 'show']);
    Route::post('/announcements/{id}/read', [AnnouncementController::class, 'markRead']);
    Route::post('/announcements/{id}/dismiss', [AnnouncementController::class, 'dismiss']);

    // ─── Platform billing reminders (SaaS invoices owed by this gym) ─────
    // Owner-only and gym-scoped inside the controller. "I have paid" only
    // opens a claim for super-admin review; it never marks anything paid.
    Route::get('/billing/reminders', [BillingReminderController::class, 'index']);
    Route::post('/billing/reminders/{id}/settle', [BillingReminderController::class, 'settle']);
    Route::post('/billing/reminders/{id}/dismiss', [BillingReminderController::class, 'dismiss']);
});

// ─── Super-admin routes (platform-wide) ────────────────────────────────────
Route::prefix('super-admin')->middleware(['auth:sanctum', \App\Http\Middleware\RequireSuperAdmin::class])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/gyms', [SuperAdminController::class, 'index']);
    Route::get('/gyms/{id}', [SuperAdminController::class, 'show']);
    Route::post('/gyms', [SuperAdminController::class, 'store']);
    Route::patch('/gyms/{id}', [SuperAdminController::class, 'update']);
    Route::post('/gyms/{id}/toggle-active', [SuperAdminController::class, 'toggleActive']);
    // Access & feature controls (suspension + members export) and their audit trail.
    Route::post('/gyms/{id}/suspend', [SuperAdminController::class, 'suspend']);
    Route::post('/gyms/{id}/reactivate', [SuperAdminController::class, 'reactivate']);
    Route::patch('/gyms/{id}/features', [SuperAdminController::class, 'updateFeatures']);
    Route::get('/gyms/{id}/control-events', [SuperAdminController::class, 'controlEvents']);
    Route::delete('/gyms/{id}', [SuperAdminController::class, 'destroy']);

    // Self-onboarding review queue
    Route::get('/gym-requests', [GymRequestController::class, 'index']);
    Route::get('/gym-requests/{id}', [GymRequestController::class, 'show']);
    Route::patch('/gym-requests/{id}', [GymRequestController::class, 'update']);
    Route::post('/gym-requests/{id}/logo', [GymRequestController::class, 'uploadLogo']);
    Route::post('/gym-requests/{id}/approve', [GymRequestController::class, 'approve']);
    Route::post('/gym-requests/{id}/decline', [GymRequestController::class, 'decline']);
    Route::post('/gym-requests/{id}/reopen', [GymRequestController::class, 'reopen']);
    Route::post('/gym-requests/{id}/resend-email', [GymRequestController::class, 'resendEmail']);

    // Plans
    Route::get('/plans', [SaasPlanController::class, 'index']);
    Route::post('/plans', [SaasPlanController::class, 'store']);
    Route::patch('/plans/{id}', [SaasPlanController::class, 'update']);
    Route::delete('/plans/{id}', [SaasPlanController::class, 'destroy']);

    // Payments / Invoices
    Route::get('/invoices', [SaasPlanController::class, 'invoices']);
    Route::post('/invoices', [SaasPlanController::class, 'createInvoice']);
    Route::get('/invoices/awaiting-count', [SaasPlanController::class, 'awaitingCount']);
    Route::post('/invoices/{id}/mark-paid', [SaasPlanController::class, 'markPaid']);
    Route::post('/invoices/{id}/confirm-settlement', [SaasPlanController::class, 'confirmSettlement']);
    Route::post('/invoices/{id}/reject-settlement', [SaasPlanController::class, 'rejectSettlement']);
    Route::post('/invoices/{id}/cancel', [SaasPlanController::class, 'cancelInvoice']);
    Route::delete('/invoices/{id}', [SaasPlanController::class, 'deleteInvoice']);

    // Landing page client logos (carousel)
    Route::get('/client-logos', [ClientLogoController::class, 'index']);
    Route::post('/client-logos', [ClientLogoController::class, 'store']);
    Route::post('/client-logos/upload', [ClientLogoController::class, 'upload']);
    Route::post('/client-logos/reorder', [ClientLogoController::class, 'reorder']);
    Route::patch('/client-logos/{id}', [ClientLogoController::class, 'update']);
    Route::delete('/client-logos/{id}', [ClientLogoController::class, 'destroy']);

    // "What's New" product announcements (authoring side)
    Route::get('/announcements', [AnnouncementAdminController::class, 'index']);
    Route::post('/announcements', [AnnouncementAdminController::class, 'store']);
    Route::post('/announcements/upload', [AnnouncementAdminController::class, 'upload']);
    Route::get('/announcements/{id}', [AnnouncementAdminController::class, 'show']);
    Route::patch('/announcements/{id}', [AnnouncementAdminController::class, 'update']);
    Route::post('/announcements/{id}/publish', [AnnouncementAdminController::class, 'publish']);
    Route::post('/announcements/{id}/unpublish', [AnnouncementAdminController::class, 'unpublish']);
    Route::delete('/announcements/{id}', [AnnouncementAdminController::class, 'destroy']);

    // Landing page leads
    Route::get('/leads', [LeadController::class, 'index']);
    Route::post('/leads/{id}/toggle-contacted', [LeadController::class, 'toggleContacted']);
    Route::delete('/leads/{id}', [LeadController::class, 'destroy']);
});
