<?php

declare(strict_types=1);

use App\Modules\Academic\AcademicServiceProvider;
use App\Modules\Addons\Canteen\CanteenServiceProvider;
use App\Modules\Addons\Certificates\CertificatesServiceProvider;
use App\Modules\Addons\Events\EventsServiceProvider;
use App\Modules\Addons\Forms\FormsServiceProvider;
use App\Modules\Addons\Hr\HrServiceProvider;
use App\Modules\Addons\Inventory\InventoryServiceProvider;
use App\Modules\Addons\Library\LibraryServiceProvider;
use App\Modules\Addons\LiveClass\LiveClassServiceProvider;
use App\Modules\Addons\Transport\TransportServiceProvider;
use App\Modules\Ai\AiServiceProvider;
use App\Modules\Analytics\AnalyticsServiceProvider;
use App\Modules\Assessment\AssessmentServiceProvider;
use App\Modules\Attendance\AttendanceServiceProvider;
use App\Modules\Backoffice\BackofficeServiceProvider;
use App\Modules\Booking\BookingServiceProvider;
use App\Modules\Communication\CommunicationServiceProvider;
use App\Modules\Content\ContentServiceProvider;
use App\Modules\Curriculum\CurriculumServiceProvider;
use App\Modules\Documents\DocumentsServiceProvider;
use App\Modules\Files\FilesServiceProvider;
use App\Modules\Finance\FinanceServiceProvider;
use App\Modules\Grading\GradingServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Imports\ImportsServiceProvider;
use App\Modules\Notification\NotificationServiceProvider;
use App\Modules\Nursery\NurseryServiceProvider;
use App\Modules\People\PeopleServiceProvider;
use App\Modules\Reporting\ReportingServiceProvider;
use App\Modules\Scheduling\SchedulingServiceProvider;
use App\Modules\Support\SupportServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use App\Modules\University\UniversityServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\ModuleServiceProvider;
use App\Providers\PlatformServiceProvider;

return [
    AppServiceProvider::class,
    PlatformServiceProvider::class,
    ModuleServiceProvider::class,
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
    NotificationServiceProvider::class,
    FilesServiceProvider::class,
    DocumentsServiceProvider::class,
    AcademicServiceProvider::class,
    PeopleServiceProvider::class,
    ImportsServiceProvider::class,
    CurriculumServiceProvider::class,
    SchedulingServiceProvider::class,
    AttendanceServiceProvider::class,
    FinanceServiceProvider::class,
    GradingServiceProvider::class,
    ContentServiceProvider::class,
    AiServiceProvider::class,
    AssessmentServiceProvider::class,
    CommunicationServiceProvider::class,
    SupportServiceProvider::class,
    BookingServiceProvider::class,
    AnalyticsServiceProvider::class,
    BackofficeServiceProvider::class,
    NurseryServiceProvider::class,
    UniversityServiceProvider::class,
    ReportingServiceProvider::class,
    TransportServiceProvider::class,
    LibraryServiceProvider::class,
    InventoryServiceProvider::class,
    HrServiceProvider::class,
    CanteenServiceProvider::class,
    EventsServiceProvider::class,
    CertificatesServiceProvider::class,
    FormsServiceProvider::class,
    LiveClassServiceProvider::class,
];
