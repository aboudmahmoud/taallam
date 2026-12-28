<?php

declare(strict_types=1);

use App\Modules\Addons\Canteen\CanteenSweeps;
use App\Modules\Addons\Certificates\CertificateService;
use App\Modules\Analytics\Projections\AnalyticsRebuild;
use App\Modules\Analytics\Warnings\EarlyWarnings;
use App\Modules\Assessment\Console\AutoSubmitAttempts;
use App\Modules\Backoffice\Onboarding\InstitutionSeeding;
use App\Modules\Backoffice\Plans\PlatformMetering;
use App\Modules\Backoffice\Plans\SubscriptionService;
use App\Modules\Backoffice\Support\SupportAccessService;
use App\Modules\Booking\Bookings\TutoringFinance;
use App\Modules\Booking\Bookings\TutoringSweeps;
use App\Modules\Booking\Learners\LearnerService;
use App\Modules\Booking\Offerings\OfferingService;
use App\Modules\Communication\Moderation\ChatSweeps;
use App\Modules\Communication\Realtime\ChatRealtime;
use App\Modules\Files\FilesService;
use App\Modules\Finance\Jobs\FinanceJobs;
use App\Modules\Finance\Payments\OnlinePayments;
use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Auth\ConsolePasswords;
use App\Modules\Identity\Auth\IdentityAuthenticator;
use App\Modules\Identity\Auth\PhoneSignIn;
use App\Modules\Identity\Users\PlatformOperator;
use App\Modules\Notification\Delivery\DeliveryDispatcher;
use App\Modules\Nursery\Reports\DailyReportSender;
use App\Modules\Support\Tickets\SupportSweeps;
use App\Modules\Tenancy\Api\TenantAdministration;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Realtime\Gateway\StompGateway;

return [

    /*
    | Classes (or namespaces, ending in "\") allowed to set the tenant context or call
    | SystemAccess::asSystem()/asPlatform() (03 §5.1 L6). Everything else gets SystemAccessDenied.
    | Add a module class here only after review, with an isolation test for its path.
    */
    'system_callers' => [
        // Nursery (P11-T04): the daily reports go out at each nursery's own time.
        DailyReportSender::class,
        // Back office (P11-T02/T03): the platform path over institutions, metering and support access with consent.
        TenantAdministration::class,
        SubscriptionService::class,
        PlatformMetering::class,
        InstitutionSeeding::class,
        SupportAccessService::class,
        'App\\Platform\\',
        // Sign-in resolves the tenant named by the token or the request before a context exists.
        IdentityAuthenticator::class,
        AuthService::class,
        // identity:set-password: the server owner sets a password where no SMS provider sends sign-in codes (audited).
        ConsolePasswords::class,
        // platform:ensure-operator: the server owner makes the platform operator without the queue (audited).
        PlatformOperator::class,
        // Phone sign-in sends the code in the context of the institution that knows the phone.
        PhoneSignIn::class,
        // Provisioning finishes a new tenant as the system (branch, flags, provisioned event).
        TenancyApi::class,
        // A signed download link names its tenant; the signature, not a caller, authorizes it.
        FilesService::class,
        // Notification delivery runs after the request, as the system user of the notification's tenant.
        DeliveryDispatcher::class,
        // A gateway's signed notification names its checkout; the routing row says which tenant it belongs to.
        OnlinePayments::class,
        // The daily finance run goes through every active tenant as its system.
        FinanceJobs::class,
        // Chat retention goes through every active tenant as its system.
        ChatSweeps::class,
        // The gateway runs each frame in its session's context; chat events and presence arrive outside any session.
        StompGateway::class,
        ChatRealtime::class,
        // Overdue tickets and plan reviews, in every active tenant.
        SupportSweeps::class,
        // Replays the outbox into the analytics read models.
        AnalyticsRebuild::class,
        // The daily early-warning pass, in every active tenant.
        EarlyWarnings::class,
        // The public tutoring catalog and learner signup name their tenant by its code.
        OfferingService::class,
        LearnerService::class,
        // Tutoring bills as the tenant once the booking rules have decided who may act (Kotlin runAsTenant).
        TutoringFinance::class,
        // The public page checks a certificate in the tenant its code names.
        CertificateService::class,
        // Unpaid canteen top-ups, in every active tenant.
        CanteenSweeps::class,
        // Seat holds, waitlists and finished sessions, in every active tenant.
        TutoringSweeps::class,
        // Online attempts past their time are submitted, in every active tenant.
        AutoSubmitAttempts::class,
    ],

    /*
    | Queued jobs of these namespaces must be TenantAware or #[SystemJob] (P01-T05).
    */
    'checked_job_namespaces' => [
        'App\\',
    ],

];
