<?php

declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\ApplicationController;
use App\Controllers\AuditController;
use App\Controllers\AuthController;
use App\Controllers\BillingHookController;
use App\Controllers\BranchController;
use App\Controllers\ComplianceController;
use App\Controllers\CourseController;
use App\Controllers\DashboardController;
use App\Controllers\DiaryController;
use App\Controllers\EnrolmentController;
use App\Controllers\HealthController;
use App\Controllers\IncidentController;
use App\Controllers\InstructorController;
use App\Controllers\LearnerController;
use App\Controllers\LegalController;
use App\Controllers\LearnerPortalController;
use App\Controllers\LessonController;
use App\Controllers\MpesaController;
use App\Controllers\MpesaHookController;
use App\Controllers\MpesaSettingsController;
use App\Controllers\PaymentController;
use App\Controllers\PlatformBillingController;
use App\Controllers\PlatformController;
use App\Controllers\PlatformLookupController;
use App\Controllers\PlatformSchoolController;
use App\Controllers\PlatformStaffController;
use App\Controllers\PlatformStatusController;
use App\Controllers\PublicSchoolController;
use App\Controllers\ReportController;
use App\Controllers\RoleController;
use App\Controllers\SettingsController;
use App\Controllers\SetupController;
use App\Controllers\SignupController;
use App\Controllers\SmsController;
use App\Controllers\StaffController;
use App\Controllers\StatusController;
use App\Controllers\SubscriptionController;
use App\Controllers\TodayController;
use App\Controllers\VehicleController;
use App\Core\Config;
use App\Core\Router;

// Every state-changing route is POST and gets the CSRF check from the kernel,
// except the Daraja callbacks (`nocsrf`), which carry a per-school secret token instead.
// `can:a|b` passes when the user holds any of the codes; services check branch scope again.
return static function (Router $r, Config $config): void {
    $r->get('/', [AuthController::class, 'home'], 'home');
    $r->get('/health', [HealthController::class, 'show'], 'health');
    $r->get('/status', [StatusController::class, 'show'], 'status', ['throttle:status,120,60']);
    $r->get('/status.json', [StatusController::class, 'json'], 'status.json', ['throttle:status,120,60']);
    $r->get('/terms', [LegalController::class, 'terms'], 'legal.terms');
    $r->get('/privacy', [LegalController::class, 'privacy'], 'legal.privacy');
    $r->get('/login', [AuthController::class, 'showLogin'], 'login', ['guest']);
    $r->post('/login', [AuthController::class, 'login'], 'login.submit', ['guest', 'throttle:login,30,60']);
    // A demo box (APP_DEMO=1) signs in by role, no password: the login page buttons post here.
    $r->post('/login/demo', [AuthController::class, 'demoLogin'], 'login.demo', ['guest', 'throttle:demo_login,60,60']);
    $r->post('/logout', [AuthController::class, 'logout'], 'logout', ['auth']);

    // Platform staff sign in on their own address (ADMIN_URL, default
    // /platform/login), so the staff portal is not reached through the school
    // login page. Anything that is not a clean path or that collides with an
    // existing route falls back to the default.
    $adminPath = '/' . ltrim($config->string('ADMIN_URL', '/platform/login'), '/');
    if (!preg_match('#^/[A-Za-z0-9][A-Za-z0-9/_-]{0,60}$#', $adminPath) || str_ends_with($adminPath, '/')
        || in_array($adminPath, ['/login', '/logout', '/platform', '/health', '/status', '/status.json', '/terms', '/privacy'], true)) {
        $adminPath = '/platform/login';
    }
    $r->get($adminPath, [AuthController::class, 'showPlatformLogin'], 'platform.login', ['guest']);
    $r->post($adminPath, [AuthController::class, 'platformLogin'], 'platform.login.submit', ['guest', 'throttle:login,30,60']);

    // Public sign-up (SIGNUP_ENABLED): the form, then a 6-digit SMS code, then the new school.
    $r->get('/signup', [SignupController::class, 'show'], 'signup', ['guest']);
    $r->post('/signup', [SignupController::class, 'start'], 'signup.submit', ['guest', 'throttle:signup,10,3600']);
    $r->get('/signup/confirm', [SignupController::class, 'showConfirm'], 'signup.confirm', ['guest']);
    $r->post('/signup/confirm', [SignupController::class, 'confirm'], 'signup.confirm.submit', ['guest', 'throttle:signup_confirm,30,900']);
    $r->post('/signup/resend', [SignupController::class, 'resend'], 'signup.resend', ['guest', 'throttle:signup_resend,10,3600']);

    // The learner's own link: no account, the token and a one-time SMS code are the access.
    $r->get('/s/{school}/l/{token}', [LearnerPortalController::class, 'show'], 'learner.link', ['throttle:learner_link,60,60', 'learner_tenant']);
    $r->post('/s/{school}/l/{token}/code', [LearnerPortalController::class, 'sendCode'], 'learner.code', ['throttle:learner_code,5,900', 'learner_tenant']);
    $r->post('/s/{school}/l/{token}/verify', [LearnerPortalController::class, 'verify'], 'learner.verify', ['throttle:learner_verify,20,900', 'learner_tenant']);
    $r->post('/s/{school}/l/{token}/pay/{enrolmentId}', [LearnerPortalController::class, 'pay'], 'learner.pay', ['throttle:learner_pay,10,900', 'learner_tenant']);

    // The public school site: home plus About, Courses, Apply, Check status and
    // Contact pages, plus the enquiry, apply and check-code form posts. No login.
    $r->get('/s/{school}', [PublicSchoolController::class, 'home'], 'school.page', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/about', [PublicSchoolController::class, 'about'], 'school.about', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/courses', [PublicSchoolController::class, 'courses'], 'school.courses', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/apply', [PublicSchoolController::class, 'applyForm'], 'school.apply', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/contact', [PublicSchoolController::class, 'contact'], 'school.contact', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/check', [PublicSchoolController::class, 'check'], 'school.check', ['throttle:public_page,120,60', 'public_tenant']);
    $r->get('/s/{school}/media/{file}', [PublicSchoolController::class, 'media'], 'school.media', ['throttle:public_page,240,60', 'public_tenant']);
    $r->post('/s/{school}/enquire', [PublicSchoolController::class, 'enquire'], 'school.enquire', ['throttle:public_form,10,900', 'public_tenant']);
    $r->post('/s/{school}/apply', [PublicSchoolController::class, 'apply'], 'school.apply.submit', ['throttle:public_form,10,900', 'public_tenant']);
    $r->post('/s/{school}/check/code', [PublicSchoolController::class, 'checkCode'], 'school.check.code', ['throttle:learner_code,5,900', 'public_tenant']);
    $r->post('/s/{school}/check/verify', [PublicSchoolController::class, 'checkVerify'], 'school.check.verify', ['throttle:learner_verify,20,900', 'public_tenant']);

    // Daraja callbacks. The paths avoid the words "mpesa" and "safaricom", which Daraja refuses in URLs.
    $hook = ['nocsrf', 'throttle:hooks,1200,60'];
    // Subscription payments to the platform's own shortcode (PLATFORM_MPESA_CALLBACK_TOKEN).
    $r->post('/hooks/platform/{token}/stk', [BillingHookController::class, 'stk'], 'hooks.platform.stk', $hook);
    $r->post('/hooks/platform/{token}/c2b/confirm', [BillingHookController::class, 'confirm'], 'hooks.platform.c2b.confirm', $hook);
    $r->post('/hooks/platform/{token}/c2b/validate', [BillingHookController::class, 'validate'], 'hooks.platform.c2b.validate', $hook);
    $r->post('/hooks/{token}/stk', [MpesaHookController::class, 'stk'], 'hooks.stk', $hook);
    $r->post('/hooks/{token}/c2b/confirm', [MpesaHookController::class, 'confirm'], 'hooks.c2b.confirm', $hook);
    $r->post('/hooks/{token}/c2b/validate', [MpesaHookController::class, 'validate'], 'hooks.c2b.validate', $hook);

    // The platform portal, for platform staff (users with no school). Anyone else gets a 404.
    $r->group('/platform', ['auth', 'platform'], static function (Router $r): void {
        $r->get('', [PlatformController::class, 'overview'], 'platform.overview');
        $r->get('/account/password', [PlatformController::class, 'editPassword'], 'platform.password');
        $r->post('/account/password', [PlatformController::class, 'updatePassword'], 'platform.password.update', ['throttle:password,10,300']);
        $r->post('/support/end', [PlatformController::class, 'endSupport'], 'platform.support.end');

        $r->get('/schools', [PlatformSchoolController::class, 'index'], 'platform.schools', ['can:platform.schools.view']);
        $r->get('/schools/new', [PlatformSchoolController::class, 'create'], 'platform.schools.create', ['can:platform.schools.create']);
        $r->post('/schools', [PlatformSchoolController::class, 'store'], 'platform.schools.store', ['can:platform.schools.create']);
        $r->get('/schools/{id}', [PlatformSchoolController::class, 'show'], 'platform.schools.show', ['can:platform.schools.view']);
        $r->get('/schools/{id}/edit', [PlatformSchoolController::class, 'edit'], 'platform.schools.edit', ['can:platform.schools.update']);
        $r->post('/schools/{id}', [PlatformSchoolController::class, 'update'], 'platform.schools.update', ['can:platform.schools.update']);
        $r->post('/schools/{id}/trial', [PlatformSchoolController::class, 'extendTrial'], 'platform.schools.trial', ['can:platform.trials.extend']);
        $r->post('/schools/{id}/plan', [PlatformSchoolController::class, 'changePlan'], 'platform.schools.plan', ['can:platform.schools.change_plan']);
        $r->post('/schools/{id}/public-page', [PlatformSchoolController::class, 'publicPage'], 'platform.schools.public_page', ['can:platform.schools.public_page']);
        $r->post('/schools/{id}/suspend', [PlatformSchoolController::class, 'suspend'], 'platform.schools.suspend', ['can:platform.schools.suspend']);
        $r->post('/schools/{id}/reactivate', [PlatformSchoolController::class, 'reactivate'], 'platform.schools.reactivate', ['can:platform.schools.reactivate']);
        $r->post('/schools/{id}/reopen-closed', [PlatformSchoolController::class, 'reopenClosed'], 'platform.schools.reopen_closed', ['can:platform.schools.reopen_closed']);
        $r->post('/schools/{id}/invoice', [PlatformSchoolController::class, 'issueInvoice'], 'platform.schools.invoice', ['can:platform.invoices.issue']);
        $r->post('/schools/{id}/credit', [PlatformSchoolController::class, 'adjustCredit'], 'platform.schools.credit', ['can:platform.sms_credit.adjust']);
        $r->post('/schools/{id}/notes', [PlatformSchoolController::class, 'addNote'], 'platform.schools.notes', ['can:platform.support.notes_manage']);
        $r->post('/notes/{id}/delete', [PlatformSchoolController::class, 'deleteNote'], 'platform.notes.delete', ['can:platform.support.notes_manage']);
        $r->get('/schools/{id}/delete', [PlatformSchoolController::class, 'confirmDelete'], 'platform.schools.delete', ['can:platform.schools.delete']);
        $r->post('/schools/{id}/delete', [PlatformSchoolController::class, 'delete'], 'platform.schools.destroy', ['can:platform.schools.delete']);
        $r->post('/schools/{id}/restore', [PlatformSchoolController::class, 'restore'], 'platform.schools.restore', ['can:platform.schools.restore']);
        $r->post('/schools/{id}/support', [PlatformSchoolController::class, 'support'], 'platform.schools.support', ['can:platform.schools.impersonate']);

        $r->get('/plans', [PlatformBillingController::class, 'plans'], 'platform.plans', ['can:platform.plans.view']);
        $r->get('/plans/{id}/edit', [PlatformBillingController::class, 'editPlan'], 'platform.plans.edit', ['can:platform.plans.manage']);
        $r->post('/plans/{id}', [PlatformBillingController::class, 'updatePlan'], 'platform.plans.update', ['can:platform.plans.manage']);
        $r->get('/invoices', [PlatformBillingController::class, 'invoices'], 'platform.invoices', ['can:platform.invoices.view']);
        $r->get('/invoices/{id}', [PlatformBillingController::class, 'invoice'], 'platform.invoices.show', ['can:platform.invoices.view']);
        $r->post('/invoices/{id}/payments', [PlatformBillingController::class, 'recordPayment'], 'platform.invoices.pay', ['can:platform.invoices.record_payment']);
        $r->post('/invoices/{id}/void', [PlatformBillingController::class, 'void'], 'platform.invoices.void', ['can:platform.invoices.void']);
        $r->get('/payments', [PlatformBillingController::class, 'payments'], 'platform.payments', ['can:platform.invoices.view|platform.payments.match']);
        $r->post('/payments/{id}/match', [PlatformBillingController::class, 'match'], 'platform.payments.match', ['can:platform.payments.match']);
        $r->post('/payments/{id}/dismiss', [PlatformBillingController::class, 'dismiss'], 'platform.payments.dismiss', ['can:platform.payments.match']);

        $r->get('/staff', [PlatformStaffController::class, 'index'], 'platform.staff', ['can:platform.staff.view']);
        $r->get('/staff/new', [PlatformStaffController::class, 'create'], 'platform.staff.create', ['can:platform.staff.create']);
        $r->post('/staff', [PlatformStaffController::class, 'store'], 'platform.staff.store', ['can:platform.staff.create']);
        $r->get('/staff/{id}', [PlatformStaffController::class, 'show'], 'platform.staff.show', ['can:platform.staff.view']);
        $r->get('/staff/{id}/edit', [PlatformStaffController::class, 'edit'], 'platform.staff.edit', ['can:platform.staff.update']);
        $r->post('/staff/{id}', [PlatformStaffController::class, 'update'], 'platform.staff.update', ['can:platform.staff.update']);
        $r->post('/staff/{id}/active', [PlatformStaffController::class, 'setActive'], 'platform.staff.active', ['can:platform.staff.deactivate']);
        $r->get('/staff/{id}/password', [PlatformStaffController::class, 'editPassword'], 'platform.staff.password', ['can:platform.staff.reset_password']);
        $r->post('/staff/{id}/password', [PlatformStaffController::class, 'resetPassword'], 'platform.staff.password.update', ['can:platform.staff.reset_password']);
        $r->post('/staff/{id}/roles', [PlatformStaffController::class, 'assignRole'], 'platform.staff.roles.assign', ['can:platform.staff.assign_roles']);
        $r->post('/staff/{id}/roles/{assignmentId}/revoke', [PlatformStaffController::class, 'revokeRole'], 'platform.staff.roles.revoke', ['can:platform.staff.assign_roles']);

        $r->get('/roles', [PlatformStaffController::class, 'roles'], 'platform.roles', ['can:platform.roles.view']);
        $r->get('/roles/new', [PlatformStaffController::class, 'createRole'], 'platform.roles.create', ['can:platform.roles.create']);
        $r->post('/roles', [PlatformStaffController::class, 'storeRole'], 'platform.roles.store', ['can:platform.roles.create']);
        $r->get('/roles/{id}', [PlatformStaffController::class, 'editRole'], 'platform.roles.edit', ['can:platform.roles.view']);
        $r->post('/roles/{id}', [PlatformStaffController::class, 'updateRole'], 'platform.roles.update', ['can:platform.roles.update']);
        $r->post('/roles/{id}/delete', [PlatformStaffController::class, 'deleteRole'], 'platform.roles.delete', ['can:platform.roles.delete']);

        $r->get('/lookups', [PlatformLookupController::class, 'index'], 'platform.lookups', ['can:platform.lookups.view']);
        $r->get('/lookups/{table}', [PlatformLookupController::class, 'show'], 'platform.lookups.show', ['can:platform.lookups.view']);
        $r->post('/lookups/{table}', [PlatformLookupController::class, 'store'], 'platform.lookups.store', ['can:platform.lookups.create']);
        $r->get('/lookups/{table}/{id}/edit', [PlatformLookupController::class, 'edit'], 'platform.lookups.edit', ['can:platform.lookups.update']);
        $r->post('/lookups/{table}/{id}', [PlatformLookupController::class, 'update'], 'platform.lookups.update', ['can:platform.lookups.update']);

        $r->get('/health', [PlatformController::class, 'health'], 'platform.health', ['can:platform.health.view']);
        $r->post('/maintenance', [PlatformController::class, 'maintenance'], 'platform.maintenance', ['can:platform.maintenance.toggle']);
        $r->get('/audit', [PlatformController::class, 'audit'], 'platform.audit', ['can:platform.audit.view']);
        $r->get('/status', [PlatformStatusController::class, 'index'], 'platform.status', ['can:platform.status_page.manage']);
        $r->post('/status', [PlatformStatusController::class, 'store'], 'platform.status.store', ['can:platform.status_page.manage']);
        $r->get('/status/{id}/edit', [PlatformStatusController::class, 'edit'], 'platform.status.edit', ['can:platform.status_page.manage']);
        $r->post('/status/{id}', [PlatformStatusController::class, 'update'], 'platform.status.update', ['can:platform.status_page.manage']);
        $r->post('/status/{id}/delete', [PlatformStatusController::class, 'delete'], 'platform.status.delete', ['can:platform.status_page.manage']);
    });

    // The staff app of a school. The public school page will live at /s/{school}.
    $r->group('/s/{school}/app', ['auth', 'tenant'], static function (Router $r): void {
        $r->get('', [DashboardController::class, 'show'], 'school.dashboard', ['can:dashboard.view|dashboard.view_all_branches|dashboard.view_own']);
        $r->get('/dashboard/{block}', [DashboardController::class, 'block'], 'dashboard.block', ['can:dashboard.view|dashboard.view_all_branches']);

        $r->get('/account/password', [AccountController::class, 'editPassword'], 'account.password');
        $r->post('/account/password', [AccountController::class, 'updatePassword'], 'account.password.update', ['throttle:password,10,300']);
        $r->post('/account/marketing', [AccountController::class, 'updateMarketing'], 'account.marketing');
        $r->get('/terms/accept', [LegalController::class, 'showAccept'], 'legal.accept', ['can:subscription.accept_terms']);
        $r->post('/terms/accept', [LegalController::class, 'accept'], 'legal.accept.submit', ['can:subscription.accept_terms']);

        $r->get('/subscription', [SubscriptionController::class, 'show'], 'subscription.show', ['can:subscription.view']);
        $r->post('/subscription/plan', [SubscriptionController::class, 'changePlan'], 'subscription.plan', ['can:subscription.change_plan']);
        $r->get('/subscription/invoices/{id}', [SubscriptionController::class, 'invoice'], 'subscription.invoice', ['can:subscription.view']);
        $r->post('/subscription/invoices/{id}/pay', [SubscriptionController::class, 'pay'], 'subscription.pay', ['can:subscription.pay', 'throttle:stk,10,60']);
        $r->get('/subscription/stk/{id}', [SubscriptionController::class, 'stkStatus'], 'subscription.stk', ['can:subscription.pay']);
        $r->get('/subscription/close', [SubscriptionController::class, 'showClose'], 'subscription.close', ['can:subscription.close']);
        $r->post('/subscription/close', [SubscriptionController::class, 'close'], 'subscription.close.submit', ['can:subscription.close']);

        $r->get('/branches', [BranchController::class, 'index'], 'branches.index', ['can:branches.view']);
        $r->get('/branches/new', [BranchController::class, 'create'], 'branches.create', ['can:branches.create']);
        $r->post('/branches', [BranchController::class, 'store'], 'branches.store', ['can:branches.create']);
        $r->get('/branches/{id}', [BranchController::class, 'show'], 'branches.show', ['can:branches.view']);
        $r->get('/branches/{id}/edit', [BranchController::class, 'edit'], 'branches.edit', ['can:branches.update']);
        $r->post('/branches/{id}', [BranchController::class, 'update'], 'branches.update', ['can:branches.update']);
        $r->post('/branches/{id}/delete', [BranchController::class, 'delete'], 'branches.delete', ['can:branches.delete']);
        $r->post('/branches/{id}/restore', [BranchController::class, 'restore'], 'branches.restore', ['can:branches.restore']);

        $r->get('/staff', [StaffController::class, 'index'], 'staff.index', ['can:staff.view']);
        $r->get('/staff/new', [StaffController::class, 'create'], 'staff.create', ['can:staff.create']);
        $r->post('/staff', [StaffController::class, 'store'], 'staff.store', ['can:staff.create']);
        $r->get('/staff/{id}', [StaffController::class, 'show'], 'staff.show', ['can:staff.view']);
        $r->get('/staff/{id}/edit', [StaffController::class, 'edit'], 'staff.edit', ['can:staff.update']);
        $r->post('/staff/{id}', [StaffController::class, 'update'], 'staff.update', ['can:staff.update']);
        $r->post('/staff/{id}/active', [StaffController::class, 'setActive'], 'staff.active', ['can:staff.deactivate']);
        $r->post('/staff/{id}/delete', [StaffController::class, 'delete'], 'staff.delete', ['can:staff.delete']);
        $r->post('/staff/{id}/restore', [StaffController::class, 'restore'], 'staff.restore', ['can:staff.restore']);
        $r->get('/staff/{id}/password', [StaffController::class, 'editPassword'], 'staff.password', ['can:staff.reset_password']);
        $r->post('/staff/{id}/password', [StaffController::class, 'resetPassword'], 'staff.password.update', ['can:staff.reset_password']);
        $r->post('/staff/{id}/roles', [StaffController::class, 'assignRole'], 'staff.roles.assign', ['can:roles.assign']);
        $r->post('/staff/{id}/roles/{assignmentId}/revoke', [StaffController::class, 'revokeRole'], 'staff.roles.revoke', ['can:roles.assign']);

        $r->get('/roles', [RoleController::class, 'index'], 'roles.index', ['can:roles.view']);
        $r->get('/roles/new', [RoleController::class, 'create'], 'roles.create', ['can:roles.create']);
        $r->post('/roles', [RoleController::class, 'store'], 'roles.store', ['can:roles.create']);
        $r->get('/roles/{id}', [RoleController::class, 'edit'], 'roles.edit', ['can:roles.view']);
        $r->post('/roles/{id}', [RoleController::class, 'update'], 'roles.update', ['can:roles.update']);
        $r->post('/roles/{id}/delete', [RoleController::class, 'delete'], 'roles.delete', ['can:roles.delete']);
        $r->post('/roles/{id}/duplicate', [RoleController::class, 'duplicate'], 'roles.duplicate', ['can:roles.create']);

        $r->get('/courses', [CourseController::class, 'index'], 'courses.index', ['can:courses.view']);
        $r->get('/courses/new', [CourseController::class, 'create'], 'courses.create', ['can:courses.create']);
        $r->post('/courses', [CourseController::class, 'store'], 'courses.store', ['can:courses.create']);
        $r->get('/courses/plan-fields', [CourseController::class, 'planFields'], 'courses.plan_fields', ['can:courses.create']);
        $r->get('/courses/{id}', [CourseController::class, 'show'], 'courses.show', ['can:courses.view']);
        $r->get('/courses/{id}/edit', [CourseController::class, 'edit'], 'courses.edit', ['can:courses.update']);
        $r->post('/courses/{id}', [CourseController::class, 'update'], 'courses.update', ['can:courses.update']);
        $r->post('/courses/{id}/delete', [CourseController::class, 'delete'], 'courses.delete', ['can:courses.delete']);
        $r->post('/courses/{id}/restore', [CourseController::class, 'restore'], 'courses.restore', ['can:courses.restore']);

        // Online applications and enquiries from the public school page (docs/16).
        $r->get('/applications', [ApplicationController::class, 'index'], 'applications.index', ['can:applications.view']);
        $r->get('/applications/{id}', [ApplicationController::class, 'show'], 'applications.show', ['can:applications.view']);
        $r->post('/applications/{id}/admit', [ApplicationController::class, 'admit'], 'applications.admit', ['can:applications.admit']);
        $r->post('/applications/{id}/paid', [ApplicationController::class, 'markPaid'], 'applications.paid', ['can:applications.admit']);
        $r->post('/applications/{id}/reject', [ApplicationController::class, 'reject'], 'applications.reject', ['can:applications.reject']);
        $r->get('/enquiries', [ApplicationController::class, 'enquiries'], 'enquiries.index', ['can:enquiries.view']);
        $r->get('/enquiries/{id}', [ApplicationController::class, 'enquiryShow'], 'enquiries.show', ['can:enquiries.view']);
        $r->post('/enquiries/{id}', [ApplicationController::class, 'updateEnquiry'], 'enquiries.update', ['can:enquiries.update']);

        $r->get('/cars', [VehicleController::class, 'index'], 'vehicles.index', ['can:vehicles.view']);
        $r->get('/cars/new', [VehicleController::class, 'create'], 'vehicles.create', ['can:vehicles.create']);
        $r->post('/cars', [VehicleController::class, 'store'], 'vehicles.store', ['can:vehicles.create']);
        $r->get('/cars/{id}', [VehicleController::class, 'show'], 'vehicles.show', ['can:vehicles.view']);
        $r->get('/cars/{id}/edit', [VehicleController::class, 'edit'], 'vehicles.edit', ['can:vehicles.update']);
        $r->get('/cars/{id}/check', [VehicleController::class, 'checkForm'], 'vehicles.check.form', ['can:vehicles.update']);
        $r->post('/cars/{id}/check', [VehicleController::class, 'recordCheck'], 'vehicles.check', ['can:vehicles.update']);
        $r->post('/cars/{id}', [VehicleController::class, 'update'], 'vehicles.update', ['can:vehicles.update']);
        $r->post('/cars/{id}/road', [VehicleController::class, 'setOnRoad'], 'vehicles.road', ['can:vehicles.set_off_road']);
        $r->post('/cars/{id}/delete', [VehicleController::class, 'delete'], 'vehicles.delete', ['can:vehicles.delete']);
        $r->post('/cars/{id}/restore', [VehicleController::class, 'restore'], 'vehicles.restore', ['can:vehicles.restore']);

        $r->get('/instructors', [InstructorController::class, 'index'], 'instructors.index', ['can:instructors.view']);
        $r->get('/instructors/new', [InstructorController::class, 'create'], 'instructors.create', ['can:instructors.create']);
        $r->post('/instructors', [InstructorController::class, 'store'], 'instructors.store', ['can:instructors.create']);
        $r->get('/instructors/{id}', [InstructorController::class, 'show'], 'instructors.show', ['can:instructors.view']);
        $r->get('/instructors/{id}/edit', [InstructorController::class, 'edit'], 'instructors.edit', ['can:instructors.update']);
        $r->post('/instructors/{id}', [InstructorController::class, 'update'], 'instructors.update', ['can:instructors.update']);
        $r->post('/instructors/{id}/active', [InstructorController::class, 'setActive'], 'instructors.active', ['can:instructors.deactivate']);
        $r->post('/instructors/{id}/delete', [InstructorController::class, 'delete'], 'instructors.delete', ['can:instructors.delete']);
        $r->post('/instructors/{id}/restore', [InstructorController::class, 'restore'], 'instructors.restore', ['can:instructors.restore']);

        $r->get('/reports', [ReportController::class, 'index'], 'reports.index', ['can:reports.cash_daily|reports.balances|reports.lessons_per_instructor|reports.lesson_progress']);
        $r->get('/reports/cash', [ReportController::class, 'cash'], 'reports.cash', ['can:reports.cash_daily']);
        $r->get('/reports/balances', [ReportController::class, 'balances'], 'reports.balances', ['can:reports.balances']);
        $r->get('/reports/lessons', [ReportController::class, 'lessons'], 'reports.lessons', ['can:reports.lessons_per_instructor']);
        $r->get('/reports/progress', [ReportController::class, 'progress'], 'reports.progress', ['can:reports.lesson_progress']);
        $r->get('/compliance', [ComplianceController::class, 'index'], 'compliance.index', ['can:compliance.view|compliance.alerts_view']);
        $r->post('/compliance/check', [ComplianceController::class, 'check'], 'compliance.check', ['can:compliance.alerts_view']);
        $r->post('/compliance/licence', [ComplianceController::class, 'updateLicence'], 'compliance.licence', ['can:compliance.school_licence_update']);
        $r->post('/compliance/registration', [ComplianceController::class, 'updateRegistration'], 'compliance.registration', ['can:compliance.school_registration_update']);
        $r->get('/compliance/export', [ComplianceController::class, 'export'], 'compliance.export', ['can:compliance.ntsa_export']);
        $r->get('/compliance/export/vehicles', [ComplianceController::class, 'exportVehicles'], 'compliance.export_vehicles', ['can:compliance.ntsa_export']);
        $r->get('/compliance/export/instructors', [ComplianceController::class, 'exportInstructors'], 'compliance.export_instructors', ['can:compliance.ntsa_export']);
        $r->get('/compliance/{id}/resolve', [ComplianceController::class, 'resolveForm'], 'compliance.resolve.form', ['can:compliance.alerts_resolve']);
        $r->post('/compliance/{id}/resolve', [ComplianceController::class, 'resolve'], 'compliance.resolve', ['can:compliance.alerts_resolve']);
        $r->get('/incidents', [IncidentController::class, 'index'], 'incidents.index', ['can:incidents.view']);
        $r->get('/incidents/new', [IncidentController::class, 'create'], 'incidents.create', ['can:incidents.report']);
        $r->post('/incidents', [IncidentController::class, 'store'], 'incidents.store', ['can:incidents.report']);
        $r->post('/incidents/{id}/reported', [IncidentController::class, 'markReported'], 'incidents.reported', ['can:incidents.mark_reported']);

        $r->post('/learners/{id}/link', [LearnerController::class, 'sendLink'], 'learners.link', ['can:learners.send_link', 'throttle:send_link,30,300']);
        $r->get('/today', [TodayController::class, 'show'], 'today', ['can:lessons.view_own']);
        $r->get('/diary', [DiaryController::class, 'show'], 'diary.show', ['can:diary.view_branch|diary.view_all_branches']);
        $r->get('/lessons/new', [LessonController::class, 'create'], 'lessons.create', ['can:lessons.book']);
        $r->post('/lessons', [LessonController::class, 'store'], 'lessons.store', ['can:lessons.book']);
        $r->get('/lessons/{id}', [LessonController::class, 'show'], 'lessons.show', ['can:lessons.view|lessons.view_own']);
        $r->post('/lessons/{id}', [LessonController::class, 'update'], 'lessons.update', ['can:lessons.update']);
        $r->get('/lessons/{id}/move', [LessonController::class, 'moveForm'], 'lessons.move.form', ['can:lessons.reschedule']);
        $r->post('/lessons/{id}/move', [LessonController::class, 'move'], 'lessons.move', ['can:lessons.reschedule']);
        $r->post('/lessons/{id}/drop', [LessonController::class, 'drop'], 'lessons.drop', ['can:lessons.reschedule']);
        $r->post('/lessons/{id}/done', [LessonController::class, 'complete'], 'lessons.complete', ['can:lessons.complete|lessons.complete_own']);
        $r->post('/lessons/{id}/note', [LessonController::class, 'note'], 'lessons.note', ['can:lessons.update|lessons.note_own']);
        $r->post('/lessons/{id}/missed', [LessonController::class, 'missed'], 'lessons.missed', ['can:lessons.mark_missed']);
        $r->post('/lessons/{id}/cancel', [LessonController::class, 'cancel'], 'lessons.cancel', ['can:lessons.cancel']);

        $r->get('/learners', [LearnerController::class, 'index'], 'learners.index', ['can:learners.view']);
        $r->get('/learners/export', [LearnerController::class, 'export'], 'learners.export', ['can:learners.export']);
        $r->get('/learners/new', [LearnerController::class, 'create'], 'learners.create', ['can:learners.create']);
        $r->post('/learners', [LearnerController::class, 'store'], 'learners.store', ['can:learners.create']);
        $r->get('/learners/{id}', [LearnerController::class, 'show'], 'learners.show', ['can:learners.view']);
        $r->get('/learners/{id}/edit', [LearnerController::class, 'edit'], 'learners.edit', ['can:learners.update']);
        $r->post('/learners/{id}', [LearnerController::class, 'update'], 'learners.update', ['can:learners.update']);
        $r->post('/learners/{id}/delete', [LearnerController::class, 'delete'], 'learners.delete', ['can:learners.delete']);
        $r->post('/learners/{id}/restore', [LearnerController::class, 'restore'], 'learners.restore', ['can:learners.restore']);
        $r->get('/learners/{id}/erase', [LearnerController::class, 'showErase'], 'learners.erase', ['can:learners.erase']);
        $r->post('/learners/{id}/erase', [LearnerController::class, 'erase'], 'learners.erase.submit', ['can:learners.erase']);

        $r->get('/learners/{learnerId}/enrol', [EnrolmentController::class, 'create'], 'enrolments.create', ['can:enrolments.create']);
        $r->post('/learners/{learnerId}/enrol', [EnrolmentController::class, 'store'], 'enrolments.store', ['can:enrolments.create']);
        $r->get('/enrolments/{id}/edit', [EnrolmentController::class, 'edit'], 'enrolments.edit', ['can:enrolments.update']);
        $r->post('/enrolments/{id}', [EnrolmentController::class, 'update'], 'enrolments.update', ['can:enrolments.update']);
        $r->post('/enrolments/{id}/delete', [EnrolmentController::class, 'delete'], 'enrolments.delete', ['can:enrolments.delete']);

        $r->get('/payments', [PaymentController::class, 'index'], 'payments.index', ['can:payments.view']);
        $r->get('/payments/export', [PaymentController::class, 'export'], 'payments.export', ['can:payments.export']);
        $r->get('/enrolments/{enrolmentId}/pay', [PaymentController::class, 'create'], 'payments.create', ['can:payments.record']);
        $r->post('/enrolments/{enrolmentId}/pay', [PaymentController::class, 'store'], 'payments.store', ['can:payments.record']);
        $r->get('/payments/{id}', [PaymentController::class, 'show'], 'payments.show', ['can:payments.view']);
        $r->post('/payments/{id}/reverse', [PaymentController::class, 'reverse'], 'payments.reverse', ['can:payments.reverse']);
        $r->post('/payments/{id}/reference', [PaymentController::class, 'updateReference'], 'payments.reference', ['can:payments.edit_reference']);
        $r->post('/payments/{id}/refund', [PaymentController::class, 'refund'], 'payments.refund', ['can:payments.refund']);
        $r->post('/payments/{id}/receipt-sms', [PaymentController::class, 'resendReceipt'], 'payments.receipt_sms', ['can:payments.resend_receipt', 'throttle:receipt_sms,20,60']);
        $r->post('/payments/{id}/unmatch', [MpesaController::class, 'unmatch'], 'payments.unmatch', ['can:mpesa.unmatch']);

        $r->get('/mpesa', [MpesaController::class, 'index'], 'mpesa.index', ['can:mpesa.callbacks_view']);
        $r->get('/mpesa/{id}', [MpesaController::class, 'show'], 'mpesa.show', ['can:mpesa.callbacks_view']);
        $r->post('/mpesa/{id}/match', [MpesaController::class, 'match'], 'mpesa.match', ['can:mpesa.match']);
        $r->post('/mpesa/{id}/dismiss', [MpesaController::class, 'dismiss'], 'mpesa.dismiss', ['can:mpesa.dismiss']);
        $r->get('/enrolments/{enrolmentId}/stk', [MpesaController::class, 'stkForm'], 'mpesa.stk.form', ['can:mpesa.stk_push']);
        $r->post('/enrolments/{enrolmentId}/stk', [MpesaController::class, 'stkSend'], 'mpesa.stk.send', ['can:mpesa.stk_push', 'throttle:stk,10,60']);
        $r->get('/stk/{id}', [MpesaController::class, 'stkStatus'], 'mpesa.stk.status', ['can:mpesa.stk_push']);

        $r->get('/sms', [SmsController::class, 'index'], 'sms.index', ['can:sms.view_log']);

        $r->get('/setup', [SetupController::class, 'show'], 'setup.show', ['can:settings.setup']);
        $r->post('/setup/courses', [SetupController::class, 'courses'], 'setup.courses', ['can:settings.setup']);
        $r->post('/setup/finish', [SetupController::class, 'finish'], 'setup.finish', ['can:settings.setup']);
        $r->post('/setup/reopen', [SetupController::class, 'reopen'], 'setup.reopen', ['can:settings.setup']);
        $r->get('/settings', [SettingsController::class, 'edit'], 'settings.edit', ['can:settings.view']);
        $r->post('/settings', [SettingsController::class, 'update'], 'settings.update', ['can:settings.manage']);
        $r->get('/settings/page', [ApplicationController::class, 'pageSettings'], 'settings.public_page', ['can:public_page.manage']);
        $r->post('/settings/page', [ApplicationController::class, 'savePageSettings'], 'settings.public_page.update', ['can:public_page.manage']);
        $r->post('/settings/page/logo', [ApplicationController::class, 'uploadPageLogo'], 'settings.public_page.logo', ['can:public_page.manage']);
        $r->post('/settings/page/photos', [ApplicationController::class, 'uploadPagePhotos'], 'settings.public_page.photos', ['can:public_page.manage']);
        $r->post('/settings/page/photos/{id}/delete', [ApplicationController::class, 'deletePagePhoto'], 'settings.public_page.photo.delete', ['can:public_page.manage']);
        $r->get('/settings/mpesa', [MpesaSettingsController::class, 'edit'], 'mpesa.settings', ['can:mpesa.credentials_manage']);
        $r->post('/settings/mpesa', [MpesaSettingsController::class, 'update'], 'mpesa.settings.update', ['can:mpesa.credentials_manage']);
        $r->post('/settings/mpesa/test', [MpesaSettingsController::class, 'test'], 'mpesa.settings.test', ['can:mpesa.credentials_manage', 'throttle:daraja,10,60']);
        $r->post('/settings/mpesa/register', [MpesaSettingsController::class, 'register'], 'mpesa.settings.register', ['can:mpesa.credentials_manage', 'throttle:daraja,10,60']);
        $r->get('/settings/sms', [SmsController::class, 'editSettings'], 'sms.settings', ['can:settings.reminders_manage']);
        $r->post('/settings/sms', [SmsController::class, 'updateSettings'], 'sms.settings.update', ['can:settings.reminders_manage']);
        $r->post('/settings/sms/test', [SmsController::class, 'test'], 'sms.settings.test', ['can:settings.reminders_manage', 'throttle:sms_test,5,60']);

        $r->get('/audit', [AuditController::class, 'index'], 'audit.index', ['can:audit.view']);
    });
};
