# ibinet-sdk - Shared SDK Package

## Purpose
Core shared package containing models, helpers, services, and middleware used by all Ibinet apps.

## Package Info
- **Name**: `san-teknologi-asia/ibinet-sdk`
- **Type**: `library`
- **Location**: `d:/Project/laragon/www/ibinet-sdk`
- **Apps using**: idc, ier, omc, ifos, ibinet-sso

## Contents

### Models (63 in `Ibinet\Models\`)
**Core Auth**: User, Role, Permission, RolePermission, Application, ApplicationModule
**Projects**: Project, ProjectRemote, ProjectWorkType, ProjectRequirement
**Remotes**: Remote, RemoteType, RemoteHelpdesk, RemoteFinance, RemoteSerial, RemotePic, RemoteTerritory, RemoteActiveHistory
**Geography**: Province, City, District, Village (Indonesia), Region, Zone
**Expenses**: ExpenseReport, ExpenseReportLocation, ExpenseReportRemote, ExpenseReportBalance, ExpenseReportRequest, ExpenseReportActivity, ExpenseReportHistory, ExpenseCategory
**Tickets**: Ticket, TicketTimer, TicketRemote, TicketProtest
**Borrowing**: TechnicianBorrow, TechnicianBorrowRemote, TechnicianBorrowApproval, TechnicianBorrowContractChange
**Approvals**: ApprovalFlow, ApprovalFlowDetail, ApprovalFlowCondition, ApprovalFlowRole, ApprovalActivity, ApprovalRevisionHistory
**Other**: Client, HardwareType, HardwareBrand, HardwareVariety, WorkType, WorkUnit, HomeBase, Link, Pic, Supervision, Mounting, Satelite, Transponder, Schedule, Notification, UserDevice, Setting, Activity

### Helpers (15 in `Ibinet\Helpers\`)
- **PermissionHelper**: `has($permission)` global function
- **UserHelper**: `getUserProjectByRoles($userId, $modules)`, region/homebase arrays,
  `seesAllData($user, 'IBOS'|'IFAS')` and `projectsToView($user, $app)` ("All data", below)
- **CustomHelper**: Status constants, badge colors
- **DatatableHelper**: HTML generation for DataTables
- **ExpenseReportHelper**: Code generators (ER, request, transaction codes)
- **TicketHelper**: Ticket creation, expense assignment
- **TechnicianBorrowHelper**: Borrow codes, availability checking
- **TimeHelper**: Work time calculation, stop clock
- **DateHelper**: Date parsing, formatting
- **FormHelper**: Image upload with watermark to S3
- **NotificationHelper**: Firebase FCM push notifications
- **ActivityHelper**: Expense report activity creation
- **MapsHelper**: Google Maps geocoding
- **RouteHelper**: SSO route generation
- **ConditionalHelper**: super-admin check (by role flag), PM-for-project and technician-assignment checks
- **SettingHelper**: `setting($key)` cached settings
- **MobileDeviceHelper**: one phone per IBOS account. `signOut($userId)` revokes IBOS tokens (by name only,
  other apps share `personal_access_tokens`) and push registrations; `reset($userId)` also unbinds the phone
  (IDC > Users > Reset Device)

### Services (2 in `Ibinet\Services\`)
- **ApprovalService** (~880 lines): Multi-step approval workflow for EXPENSE and FUND_REQUEST. Supports conditional branching (SAME-PROJECT, SAME-REGION, etc.), load balancing, revision history.
  The flow is picked once, at `initStep`: `ApprovalFlowRole::flowFor()` returns the flow set for the role of the
  expense report's owner (`assignment_to`) in IDC > Approval Flow > Flow Settings, else the setting's default
  (`APPROVAL_EXPENSE_ER` / `APPROVAL_FUND_REQUEST`). E.g. finance staff on a business trip go to SPV Finance,
  technicians to SPV Implementation. A missing table, a deleted flow or one with no steps falls back to the default.
  Running requests always resolve against the flow id on their own activity rows.
- **TechnicianBorrowService** (~950 lines): Inter-project technician borrowing. Handles create, approve, contract changes, complete, cancel

### Expense report history (lock / unlock / close)
`expense_report_histories` records every lock, unlock and close of a report, with `source` USER (a person
did it) or SYSTEM (the monthly lock, a borrowing that ended, a new period's report locking the previous one;
`user_id` is then who set it off, or null for the scheduler), plus `impersonated_by` and `app`. Finance reads
it in IFAS > Expense Reports > History and the Project Financing report detail.
Never change `is_locked` / `status` with a bare bulk `->update()`: lock through
`ExpenseReportLifecycleService::lockMatching()` (or `closePreviousPeriods`, `lockBeforePeriod`,
`lockBorrowReports`), close through `finish()`, and lock/unlock selections through
`FinanceExpenseReportService`. Anything else must call `ExpenseReportHistory::record()` itself.
`FinanceExpenseReportService` has two scopes: what IFAS > Expense Reports shows (`visibleReportsFor`,
`visibleProjectsFor`: every report with "All data", none rather than a 403 without a finance project) and
what the user may change (`reportsFor`, `manageableAmong`, every lock / unlock / close: their finance
projects only, refused without one).

### Middleware
- **SSOAuthenticate**: Redirects to SSO_URL if not authenticated

### Service Providers
- **PermissionServiceProvider**: Registers `@has()` and `@canany()` Blade directives
- **ImpersonationServiceProvider**: app side of SSO impersonation (below)

## Impersonation (SSO > Users, shared by IDC / IFAS / IBOS)
A user holding `sso.user.impersonate` can sign in to SSO as someone else. SSO's token then carries
`impersonator_id` next to `user_id`; the app signs in `user_id` as usual. Each app:
- calls `ImpersonationHelper::remember($data)` in `AuthController::authentication()` right after
  `Auth::login()` (it also clears a previous impersonation on an ordinary sign-in);
- includes `@include('ibinet::impersonation.banner')` at the top of its layout's page container;
- registers `Ibinet\Providers\ImpersonationServiceProvider`, which adds the banner view, the
  `ibinet.impersonation.leave` route (signs out of the app, then SSO signs back in as the
  impersonator), and `impersonated_by` on every activity log row written while impersonating.
Who may impersonate whom is decided in SSO (`App\Support\Impersonation`), by permission only.

## Dashboard (per-user, shared by IDC / IFAS / IBOS)
- `Services/Dashboard/WidgetCatalog.php` - abstract catalog. Each app has `App\Services\DashboardWidgets`
  defining its widgets: label, type (`stat|chart|table`), size, and `permission` (string or any-of array,
  checked with `has()`). Data comes from `payload($key)`; per-viewer tweaks go in `personalise()`, never
  in `payload()` (its result can be cached for everyone).
- `Services/Dashboard/InteractsWithDashboard.php` - controller trait: page config + widget data / save
  layout / reset endpoints (`{prefix}dashboard.widgets|layout|layout.reset`).
- `resources/views/dashboard/board.blade.php` - the board (`ibinet::dashboard.board`): GridStack 9 +
  Chart.js 2, add-widget picker, edit mode. Registered by `Providers/DashboardServiceProvider`.
- `Models/UserDashboardLayout` - table `user_dashboard_layouts`, one row per (user, app). A layout is
  never shared between users; no row = the role's default layout.

## Roles and permissions only - never role ids in .env, never role names
Behaviour is decided by what admins set in IDC > Role. Never compare against an id from
`.env` (`env('ROLE_...')`), a UUID literal, or a `LIKE '%Manager%'` on a role name: ids differ
per environment, roles get recreated and renamed, and `env()` returns null once config is cached.

- **What a role may do or see is a permission.** Signed-in user: `has('ibos.ticket.protest_approve')`.
  Anyone else: `$user->hasPermission('...')`. Finding people: `User::withPermission('...')`
  (e.g. who signs a report as finance). New behaviour = new permission in the app's
  PermissionTableSeeder plus a migration in idc that creates and grants it.
- **Where a role sits in a project team** is one of two role types, `Role::KINDS`
  (`is_project_manager`, `is_technician`), ticked in IDC > Role. Use `$user->hasRoleKind(...)`,
  `User::withRoleKind(...)`. Don't add a role type for something a permission can express.
- **Fixed records** are flags on the record, set in IDC: the fund-transfer expense category is
  `expense_categories.is_fund_transfer` (`ExpenseCategory::spendable()` / `::fundTransfer()`), and
  the refund category is `expense_categories.is_refund` (`::refund()`). Technicians book returned
  money to the refund category as a normal transaction; its approved credit is a refund, not spend.
- **Seeing every row is a permission too**, never a super-admin check. A role holding "All data"
  (`ibos.data.view_all`, `ifas.data.view_all`; IDC > Role > Data Access) skips the project, region,
  home base and only-my-rows filters on that app's lists, detail pages and dashboard. A new scoped
  list must honour it: filter by `UserHelper::projectsToView($user, $app)['projects']` (empty = no
  project filter) and skip per-user filters when `UserHelper::seesAllData($user, $app)`. Checks on
  what a user may change keep `getUserProjectByRoles()`, so "All data" never widens them. Approval
  inboxes stay per approver. The IBOS mobile API does not use it.

## Global Functions
```php
has('permission.string')           // Check role permission
setting('key')                     // Get cached setting
routeProfile()                     // SSO profile URL
routeLogout()                      // SSO logout URL
routeActive('routeName')           // Check active route
```

## Blade Directives
```blade
@has('omc.dashboard.index')
    {{-- Show content if user has permission --}}
@endhas

@canany(['permission1', 'permission2'])
    {{-- Show if user has any of the permissions --}}
@endcanany
```

## Important Notes
- **No migrations** in this package - all schema from app migrations (mainly idc)
- Uses UUID for all primary keys via boot event
- Spatie Activitylog used on: Client, Project, Remote, ExpenseReportRemote, Ticket, TicketTimer, Link, RemoteFinance, RemoteHelpdesk, ProjectRemote, ProjectRequirementValue
- SoftDeletes on most models
- **Use these models in all apps** - do not create local duplicates

## Work Types
- `WorkType` model represents CM (Conditional Maintenance) and PM (Periodic Maintenance)
- CM: No visit_number, one-off issue
- PM: Has visit_number tracking (1st, 2nd, 3rd visit...)
- Linked to ExpenseReportRemote via `work_type_id`

## Role Hierarchy
- `Role` has `parent_id` for hierarchy (e.g., PM → Coordinator → Technician)
- `Role::childrenRoles()` uses MySQL recursive CTE to get all descendants
- Used for approval workflows and technician assignment flow

## Permission Structure
```
Application (e.g., 'omc')
  └── ApplicationModule (e.g., 'omc.ticket')
        └── Permission (e.g., 'omc.ticket.create')

Role
  └── RolePermission → Permission
```

## Environment Variables Needed
```
SSO_URL=https://sso.ibinet.net
AWS_BASE_URL=...
AWS_APP_CODE=...
FIREBASE_CREDENTIALS=...
GOOGLE_MAPS_API_KEY=...
```
No ROLE_* or category ids belong in .env - see "Roles and permissions only" above.

## Composer.json
```json
{
    "name": "san-teknologi-asia/ibinet-sdk",
    "require": {
        "php": "^8.1",
        "kreait/firebase-php": "^7.13",
        "spatie/laravel-activitylog": "^4.9.1",
        "league/flysystem-aws-s3-v3": "^3.29",
        "intervention/image": "^3.9",
        "ixudra/curl": "6.*",
        "maatwebsite/excel": "^3.1"
    }
}
```
