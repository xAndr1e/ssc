<?php
/**
 * ReportModel
 *
 * Read-only data layer for the SSC Reports module. It never writes to the database and
 * never keeps a copy of module data: every report is a live query over the tables the
 * other modules already own.
 *
 * Shape of every report (see run()):
 *   key, title, category, columns[], rows[], summary[], notes[], pagination, term_label
 *
 * Viewer array (built by the controller from the database, not from the session):
 *   user_id, role (superadmin|admin), is_super, is_admin
 *
 * Visibility rules mirror the module each report reads from:
 *   Documents  superadmin: all. admin: Public, SSC Officers, Admin Only, plus own uploads.
 *   Concerns   confidential tickets show reference/category/status/dates only; subject and
 *              requester are masked for admins. Descriptions and messages are never included.
 *   Elections  results and per-position vote totals only after results_published_at is set.
 *              Votes and voters are never joined. voted_at and ballot times are never output.
 *   Surveys    admin: non-draft surveys plus own drafts. Results and question analysis: the
 *              survey's creator or a superadmin only, through SurveyModel so its anonymity
 *              threshold applies. Text answers are never included.
 *   Permits    drafts are never reported.
 *
 * Every query uses prepared statements. Table and column names that vary come only from
 * the constant maps below, never from request input.
 */

require_once __DIR__ . '/Concern.php';
require_once __DIR__ . '/Document.php';
require_once __DIR__ . '/Election.php';
require_once __DIR__ . '/Organization.php';
require_once __DIR__ . '/Survey.php';

/** A rule failure with a user-safe message. getCode() is the HTTP status; getErrors() holds field errors. */
class ReportException extends RuntimeException
{
    private array $errors;

    public function __construct(string $message, int $code = 422, array $errors = [])
    {
        parent::__construct($message, $code);
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

class ReportModel
{
    public const INSTITUTION = 'Bestlink College of the Philippines – Bulacan Campus';
    public const BODY        = 'Supreme Student Council';

    public const EXPORT_LIMIT     = 5000;
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    /** Section key => [label, icon]. Only sections with at least one report are shown. */
    public const SECTIONS = [
        'users'         => ['User Management',         'fa-users-gear'],
        'officers'      => ['Officer Directory',       'fa-user-tie'],
        'organizations' => ['Organization Management', 'fa-sitemap'],
        'events'        => ['Events & Activities',     'fa-calendar-days'],
        'tasks'         => ['Task Management',         'fa-list-check'],
        'documents'     => ['Documents',               'fa-folder-open'],
        'permits'       => ['Permit Requests',         'fa-file-signature'],
        'concerns'      => ['Student Concerns',        'fa-comments'],
        'duty'          => ['Duty Monitoring',         'fa-user-clock'],
        'elections'     => ['Elections',               'fa-check-to-slot'],
        'surveys'       => ['Surveys',                 'fa-square-poll-vertical'],
    ];

    /** Lookup kind => [table, id column, label column]. The only place table names for lookups live. */
    private const REFS = [
        'term'         => ['ssc_terms', 'term_id', 'term_name'],
        'organization' => ['ssc_organizations', 'organization_id', 'organization_name'],
        'position'     => ['ssc_positions', 'position_id', 'position_name'],
        'role'         => ['ssc_roles', 'role_id', 'role_name'],
        'event'        => ['ssc_events', 'event_id', 'event_title'],
        'election'     => ['ssc_elections', 'election_id', 'election_title'],
        'survey'       => ['ssc_surveys', 'survey_id', 'survey_title'],
        'event_cat'    => ['ssc_event_categories', 'category_id', 'category_name'],
        'task_cat'     => ['ssc_task_categories', 'category_id', 'category_name'],
        'document_cat' => ['ssc_document_categories', 'category_id', 'category_name'],
        'duty_cat'     => ['ssc_duty_categories', 'category_id', 'category_name'],
    ];

    private const ID_FILTERS = ['term', 'organization', 'officer', 'position', 'role', 'event', 'election', 'survey'];

    /** Derived event status. Needs alias e = ssc_events. */
    private const EVENT_STATUS = "CASE e.event_status
        WHEN 'published' THEN CASE
            WHEN TIMESTAMP(e.start_date, e.start_time) > NOW() THEN 'upcoming'
            WHEN TIMESTAMP(e.end_date, e.end_time) < NOW() THEN 'ended'
            ELSE 'ongoing' END
        ELSE e.event_status END";

    /** Needs alias tk = ssc_tasks. */
    private const TASK_OVERDUE = "(tk.task_status IN ('pending', 'in_progress')
        AND TIMESTAMP(tk.due_date, COALESCE(tk.due_time, '23:59:59')) < NOW())";

    /** Same rule as ConcernModel. Needs alias t = ssc_concern_tickets. */
    private const CONCERN_OVERDUE = "(t.due_at IS NOT NULL AND t.due_at < NOW()
        AND t.status IN ('open', 'in_progress', 'reopened'))";

    private const LOCKED = "(u.locked_until IS NOT NULL AND u.locked_until > NOW())";

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /* ==================================================================
     * Report registry
     * ================================================================ */

    /** [key, label, type = text, map = null] => column description. */
    private static function cols(array $list): array
    {
        $out = [];
        foreach ($list as $c) {
            $out[] = ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text', 'map' => $c[3] ?? null];
        }
        return $out;
    }

    private static function same(array $values): array
    {
        return array_combine($values, $values);
    }

    /**
     * Every report. 'filters' lists the filters it understands, 'required' the ones that
     * must be present, 'enums' the allowed values (value => label) of its choice filters.
     */
    public static function reports(): array
    {
        $both = ['superadmin', 'admin'];

        $userStatus  = ['active' => 'Active', 'inactive' => 'Inactive', 'suspended' => 'Suspended'];
        $activeness  = ['active' => 'Active', 'inactive' => 'Inactive'];
        $eventStatus = ['draft' => 'Draft', 'upcoming' => 'Upcoming', 'ongoing' => 'Ongoing',
                        'ended' => 'Ended (not marked completed)', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
        $taskStatus  = ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
        $taskFilter  = $taskStatus + ['overdue' => 'Overdue'];
        $taskPrio    = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'];
        $docStatus   = ['Active' => 'Active', 'Archived' => 'Archived'];
        $docAccess   = self::same(DocumentModel::ACCESS_LEVELS);
        $permit      = ['pending' => 'Pending', 'under_review' => 'Under review', 'approved' => 'Approved',
                        'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];
        $concern     = ConcernModel::STATUS_LABELS;
        $concernPrio = ConcernModel::PRIORITY_LABELS;
        $concernCat  = self::same(ConcernModel::CATEGORIES);
        $attendance  = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused',
                        'incomplete' => 'Incomplete', 'not_recorded' => 'Not recorded'];
        $dutyStatus  = ['upcoming' => 'Upcoming', 'ongoing' => 'Ongoing', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
        $dutyReport  = ['submitted' => 'Submitted', 'reviewed' => 'Reviewed', 'revision_required' => 'Revision required'];
        $election    = ElectionModel::STATUS_LABELS;
        $candidate   = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];
        $survey      = SurveyModel::STATUS_LABELS;
        $surveyCat   = self::same(SurveyModel::CATEGORIES);
        $orgType     = self::same(Organization::TYPES);
        $publish     = ['draft' => 'Draft', 'pending' => 'Pending', 'published' => 'Published', 'unpublished' => 'Unpublished'];
        $assignment  = ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed'];
        $orgAssign   = ['active' => 'Active', 'ended' => 'Ended'];

        $reports = [

            /* ---------------- A. User Management ---------------- */
            'users.summary' => [
                'category' => 'users', 'label' => 'User Account Summary', 'method' => 'rUsersSummary',
                'description' => 'Totals by status and a breakdown of accounts by role.',
                'filters' => ['date_from', 'date_to'], 'date_label' => 'Account created',
                'columns' => self::cols([['role', 'Role'], ['total', 'Accounts', 'int'], ['active', 'Active', 'int'],
                    ['inactive', 'Inactive', 'int'], ['suspended', 'Suspended', 'int'], ['share', 'Share of accounts', 'percent']]),
            ],
            'users.listing' => [
                'category' => 'users', 'label' => 'User Account Listing', 'method' => 'rUsersListing',
                'description' => 'Every account with its role, status and creation record.',
                'filters' => ['role', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Account created',
                'enums' => ['status' => $userStatus],
                'columns' => self::cols([['person_name', 'Name'], ['role', 'Role'], ['status', 'Status', 'status', $userStatus],
                    ['created_at', 'Created', 'datetime'], ['created_by_name', 'Created by'], ['last_login_at', 'Last login', 'datetime']]),
            ],
            'users.status' => [
                'category' => 'users', 'label' => 'User Account Status', 'method' => 'rUsersStatus',
                'description' => 'Account status, failed sign-in attempts and current lockouts.',
                'filters' => ['role', 'status', 'search'],
                'enums' => ['status' => $userStatus + ['locked' => 'Locked now']],
                'columns' => self::cols([['person_name', 'Name'], ['role', 'Role'], ['status', 'Status', 'status', $userStatus],
                    ['failed_attempts', 'Failed attempts', 'int'], ['is_locked', 'Locked now', 'yesno'],
                    ['locked_until', 'Locked until', 'datetime'], ['last_login_at', 'Last login', 'datetime']]),
            ],
            'users.activity' => [
                'category' => 'users', 'label' => 'User Activity Summary', 'method' => 'rUsersActivity',
                'description' => 'Sign-in activity from account records (the system keeps no per-action user log).',
                'filters' => ['role', 'date_from', 'date_to', 'search'], 'date_label' => 'Last login',
                'columns' => self::cols([['person_name', 'Name'], ['role', 'Role'], ['status', 'Status', 'status', $userStatus],
                    ['last_login_at', 'Last login', 'datetime'], ['days_since', 'Days since login', 'int'],
                    ['failed_attempts', 'Failed attempts', 'int'], ['password_changed_at', 'Password changed', 'datetime']]),
            ],

            /* ---------------- B. Officer Directory ---------------- */
            'officers.directory' => [
                'category' => 'officers', 'label' => 'Officer Directory Report', 'method' => 'rOfficersDirectory',
                'description' => 'Officers with position, term, status and contact details.',
                'filters' => ['term', 'position', 'status', 'search'],
                'enums' => ['status' => $activeness],
                'columns' => self::cols([['person_name', 'Name'], ['ref', 'ID / Code'], ['person_type', 'Type'], ['position_name', 'Position'],
                    ['term_name', 'Term'], ['officer_status', 'Status', 'status', $activeness],
                    ['publish_status', 'Directory listing', 'status', $publish], ['contact_email', 'Email'], ['contact_number', 'Contact number']]),
            ],
            'officers.summary' => [
                'category' => 'officers', 'label' => 'Officer Information Summary', 'method' => 'rOfficersSummary',
                'description' => 'Officer records per term with active, inactive and published counts.',
                'filters' => ['term'],
                'columns' => self::cols([['term_name', 'Term'], ['total', 'Officer records', 'int'], ['active', 'Active', 'int'],
                    ['inactive', 'Inactive', 'int'], ['people', 'Distinct people', 'int'], ['published', 'Listed publicly', 'int']]),
            ],
            'officers.position' => [
                'category' => 'officers', 'label' => 'Officer Position Distribution', 'method' => 'rOfficersPosition',
                'description' => 'How many officers hold each SSC position.',
                'filters' => ['term', 'status'], 'enums' => ['status' => $activeness],
                'columns' => self::cols([['position_name', 'Position'], ['total', 'Officers', 'int'], ['active', 'Active', 'int'],
                    ['inactive', 'Inactive', 'int'], ['share', 'Share of officers', 'percent']]),
            ],
            'officers.history' => [
                'category' => 'officers', 'label' => 'Officer Assignment History', 'method' => 'rOfficersHistory',
                'description' => 'Each person once, with every position they held and the terms served.',
                'filters' => ['term', 'position', 'search'],
                'columns' => self::cols([['person_name', 'Name'], ['ref', 'ID / Code'], ['person_type', 'Type'],
                    ['terms_served', 'Terms served', 'int'], ['positions_held', 'Positions held (term)'], ['first_term', 'First term']]),
            ],

            /* ---------------- C. Organization Management ---------------- */
            'organizations.directory' => [
                'category' => 'organizations', 'label' => 'Organization Directory', 'method' => 'rOrgDirectory',
                'description' => 'Organizations with type, status and member and officer counts for a term.',
                'filters' => ['term', 'org_type', 'status', 'search'], 'enums' => ['status' => $activeness, 'org_type' => $orgType],
                'columns' => self::cols([['organization_code', 'Code'], ['organization_name', 'Organization'], ['organization_type', 'Type'],
                    ['organization_status', 'Status', 'status', $activeness], ['member_count', 'Active members', 'int'],
                    ['officer_count', 'Active officers', 'int'], ['position_count', 'Positions', 'int'], ['created_at', 'Created', 'date']]),
            ],
            'organizations.membership' => [
                'category' => 'organizations', 'label' => 'Organization Membership Report', 'method' => 'rOrgMembership',
                'description' => 'Members of each organization by term, with the position they hold.',
                'filters' => ['organization', 'term', 'status', 'search'], 'enums' => ['status' => $activeness],
                'columns' => self::cols([['organization_name', 'Organization'], ['person_name', 'Member'], ['ref', 'ID / Code'],
                    ['person_type', 'Type'], ['term_name', 'Term'], ['membership_status', 'Status', 'status', $activeness],
                    ['positions', 'Position'], ['start_date', 'Joined', 'date'], ['end_date', 'Ended', 'date']]),
            ],
            'organizations.summary' => [
                'category' => 'organizations', 'label' => 'Organization Profile Summary', 'method' => 'rOrgSummary',
                'description' => 'Organizations grouped by type, with members and officers for a term.',
                'filters' => ['term'],
                'columns' => self::cols([['group_name', 'Organization type'], ['total', 'Organizations', 'int'], ['active', 'Active', 'int'],
                    ['inactive', 'Inactive', 'int'], ['members', 'Active members', 'int'], ['officers', 'Active officers', 'int']]),
            ],
            'organizations.officers' => [
                'category' => 'organizations', 'label' => 'Organization Officer Assignments', 'method' => 'rOrgOfficers',
                'description' => 'Positions held in each organization, current and past.',
                'filters' => ['organization', 'term', 'status', 'search'], 'enums' => ['status' => $orgAssign],
                'columns' => self::cols([['organization_name', 'Organization'], ['position_name', 'Position'], ['person_name', 'Officer'],
                    ['ref', 'ID / Code'], ['term_name', 'Term'], ['assignment_status', 'Status', 'status', $orgAssign],
                    ['start_date', 'Start', 'date'], ['end_date', 'End', 'date']]),
            ],
            'organizations.status' => [
                'category' => 'organizations', 'label' => 'Organization Status Summary', 'method' => 'rOrgStatus',
                'description' => 'Active and inactive organizations with their members and officers for a term.',
                'filters' => ['term'],
                'columns' => self::cols([['group_name', 'Status'], ['total', 'Organizations', 'int'], ['members', 'Active members', 'int'],
                    ['officers', 'Active officers', 'int'], ['share', 'Share of organizations', 'percent']]),
            ],

            /* ---------------- D. Event Management ---------------- */
            'events.listing' => [
                'category' => 'events', 'label' => 'Event and Activities Listing', 'method' => 'rEventsListing',
                'description' => 'Events with dates, venue, organizers and status.',
                'filters' => ['term', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Event date',
                'category_kind' => 'event_cat', 'enums' => ['status' => $eventStatus],
                'columns' => self::cols(self::eventCols($eventStatus)),
            ],
            'events.summary' => [
                'category' => 'events', 'label' => 'Event Status Summary', 'method' => 'rEventsSummary',
                'description' => 'Events by category and status.',
                'filters' => ['term', 'date_from', 'date_to'], 'date_label' => 'Event date',
                'columns' => self::cols([['category_name', 'Category'], ['total', 'Events', 'int'], ['draft', 'Draft', 'int'],
                    ['upcoming', 'Upcoming', 'int'], ['ongoing', 'Ongoing', 'int'], ['ended', 'Ended', 'int'],
                    ['completed', 'Completed', 'int'], ['cancelled', 'Cancelled', 'int']]),
            ],
            'events.schedule' => [
                'category' => 'events', 'label' => 'Event Schedule Report', 'method' => 'rEventsSchedule',
                'description' => 'Activity-by-activity schedule of each event.',
                'filters' => ['event', 'term', 'category', 'date_from', 'date_to', 'search'], 'date_label' => 'Event date',
                'category_kind' => 'event_cat',
                'columns' => self::cols([['event_title', 'Event'], ['event_date', 'Event date', 'date'], ['activity_title', 'Activity'],
                    ['start_time', 'Start', 'time'], ['end_time', 'End', 'time'], ['assigned_person', 'In charge'], ['event_status', 'Event status', 'status', $eventStatus]]),
            ],
            'events.daterange' => [
                'category' => 'events', 'label' => 'Event Records by Date Range', 'method' => 'rEventsListing',
                'description' => 'Events that take place within a chosen period.',
                'filters' => ['date_from', 'date_to', 'category', 'status', 'term', 'search'], 'required' => ['date_from', 'date_to'],
                'date_label' => 'Event date', 'category_kind' => 'event_cat', 'enums' => ['status' => $eventStatus],
                'columns' => self::cols(self::eventCols($eventStatus)),
            ],

            /* ---------------- E. Task Management ---------------- */
            'tasks.listing' => [
                'category' => 'tasks', 'label' => 'Task Listing', 'method' => 'rTasksListing',
                'description' => 'Tasks with priority, deadline, status and assignment progress.',
                'filters' => ['term', 'category', 'status', 'priority', 'date_from', 'date_to', 'search'], 'date_label' => 'Due',
                'category_kind' => 'task_cat', 'enums' => ['status' => $taskFilter, 'priority' => $taskPrio],
                'columns' => self::cols([['task_title', 'Task'], ['category_name', 'Category'], ['term_name', 'Term'],
                    ['priority', 'Priority', 'status', $taskPrio], ['task_status', 'Status', 'status', $taskStatus],
                    ['start_date', 'Start', 'date'], ['due_date', 'Due', 'date'], ['is_overdue', 'Overdue', 'yesno'],
                    ['assignees', 'Assigned officers', 'int'], ['done', 'Completed by', 'int']]),
            ],
            'tasks.summary' => [
                'category' => 'tasks', 'label' => 'Task Status Summary', 'method' => 'rTasksSummary',
                'description' => 'Pending, ongoing, completed and overdue tasks by category.',
                'filters' => ['term', 'date_from', 'date_to'], 'date_label' => 'Due',
                'columns' => self::cols([['category_name', 'Category'], ['total', 'Tasks', 'int'], ['pending', 'Pending', 'int'],
                    ['in_progress', 'In progress', 'int'], ['completed', 'Completed', 'int'], ['cancelled', 'Cancelled', 'int'], ['overdue', 'Overdue', 'int']]),
            ],
            'tasks.accomplishment' => [
                'category' => 'tasks', 'label' => 'Task Accomplishment Report', 'method' => 'rTasksAccomplishment',
                'description' => 'Completed tasks and whether they were finished on time.',
                'filters' => ['term', 'category', 'date_from', 'date_to', 'search'], 'date_label' => 'Completed',
                'category_kind' => 'task_cat',
                'columns' => self::cols([['task_title', 'Task'], ['category_name', 'Category'], ['term_name', 'Term'], ['due_date', 'Due', 'date'],
                    ['completed_at', 'Completed', 'datetime'], ['timeliness', 'Timeliness'], ['assignees', 'Assigned officers', 'int'], ['done', 'Completed by', 'int']]),
            ],
            'tasks.assignments' => [
                'category' => 'tasks', 'label' => 'Task Assignment Report', 'method' => 'rTasksAssignments',
                'description' => 'Which officer was given which task, and how far they got.',
                'filters' => ['officer', 'term', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Assigned',
                'category_kind' => 'task_cat', 'enums' => ['status' => $assignment],
                'columns' => self::cols([['task_title', 'Task'], ['person_name', 'Officer'], ['position_name', 'Position'],
                    ['assignment_status', 'Assignment status', 'status', $assignment], ['assigned_at', 'Assigned', 'datetime'],
                    ['completed_at', 'Completed', 'datetime'], ['due_date', 'Task due', 'date'], ['priority', 'Priority', 'status', $taskPrio]]),
            ],

            /* ---------------- F. Document Management ---------------- */
            'documents.inventory' => [
                'category' => 'documents', 'label' => 'Document Inventory', 'method' => 'rDocsInventory',
                'description' => 'Documents you are allowed to see, with category, access level and size.',
                'filters' => ['term', 'category', 'status', 'access_level', 'date_from', 'date_to', 'search'], 'date_label' => 'Uploaded',
                'category_kind' => 'document_cat', 'enums' => ['status' => $docStatus, 'access_level' => $docAccess],
                'columns' => self::cols([['title', 'Title'], ['category_name', 'Category'], ['access_level', 'Access'],
                    ['status', 'Status', 'status', $docStatus], ['file_extension', 'Type'], ['file_size', 'Size', 'bytes'],
                    ['versions', 'Versions', 'int'], ['uploader_name', 'Uploaded by'], ['created_at', 'Uploaded', 'date']]),
            ],
            'documents.category' => [
                'category' => 'documents', 'label' => 'Document Category Summary', 'method' => 'rDocsCategory',
                'description' => 'Document counts and storage per category.',
                'filters' => ['term', 'access_level', 'date_from', 'date_to'], 'date_label' => 'Uploaded', 'enums' => ['access_level' => $docAccess],
                'columns' => self::cols([['category_name', 'Category'], ['total', 'Documents', 'int'], ['active', 'Active', 'int'],
                    ['archived', 'Archived', 'int'], ['size', 'Storage used', 'bytes'], ['share', 'Share of documents', 'percent']]),
            ],
            'documents.submissions' => [
                'category' => 'documents', 'label' => 'Document Submission Records', 'method' => 'rDocsSubmissions',
                'description' => 'Who uploaded what and when, newest first.',
                'filters' => ['term', 'category', 'date_from', 'date_to', 'search'], 'date_label' => 'Uploaded', 'category_kind' => 'document_cat',
                'columns' => self::cols([['created_at', 'Uploaded', 'datetime'], ['title', 'Title'], ['uploader_name', 'Uploaded by'],
                    ['category_name', 'Category'], ['access_level', 'Access'], ['versions', 'Versions', 'int'], ['status', 'Status', 'status', $docStatus]]),
            ],
            'documents.status' => [
                'category' => 'documents', 'label' => 'Document Status Summary', 'method' => 'rDocsStatus',
                'description' => 'Active and archived documents by access level.',
                'filters' => ['term', 'date_from', 'date_to'], 'date_label' => 'Uploaded',
                'columns' => self::cols([['status', 'Status'], ['access_level', 'Access level'], ['total', 'Documents', 'int'], ['size', 'Storage used', 'bytes']]),
            ],

            /* ---------------- G. Permit Requests ---------------- */
            'permits.listing' => [
                'category' => 'permits', 'label' => 'Permit Request Listing', 'method' => 'rPermitsListing',
                'description' => 'Submitted permit requests (drafts are never included).',
                'filters' => ['term', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Submitted', 'enums' => ['status' => $permit],
                'columns' => self::cols([['permit_reference', 'Reference'], ['activity_title', 'Activity'], ['organization_name', 'Organization'],
                    ['requester_name', 'Requested by'], ['activity_date', 'Activity date', 'date'], ['expected_participants', 'Participants', 'int'],
                    ['status', 'Status', 'status', $permit], ['submitted_at', 'Submitted', 'datetime'], ['reviewed_at', 'Reviewed', 'datetime']]),
            ],
            'permits.approval' => [
                'category' => 'permits', 'label' => 'Permit Approval Summary', 'method' => 'rPermitsApproval',
                'description' => 'Outcome of each approval level, using each request’s latest review round.',
                'filters' => ['term', 'date_from', 'date_to'], 'date_label' => 'Submitted',
                'columns' => self::cols([['approval_level', 'Approval level'], ['total', 'Requests', 'int'], ['pending', 'Awaiting decision', 'int'],
                    ['approved', 'Approved', 'int'], ['rejected', 'Rejected', 'int'], ['returned', 'Returned for correction', 'int']]),
            ],
            'permits.status' => [
                'category' => 'permits', 'label' => 'Permit Request Status', 'method' => 'rPermitsStatus',
                'description' => 'Requests by status with the average days to a decision.',
                'filters' => ['term', 'date_from', 'date_to'], 'date_label' => 'Submitted',
                'columns' => self::cols([['status', 'Status', 'status', $permit], ['total', 'Requests', 'int'], ['share', 'Share of requests', 'percent'],
                    ['avg_days', 'Avg. days to decision', 'decimal']]),
            ],
            'permits.history' => [
                'category' => 'permits', 'label' => 'Permit Request History', 'method' => 'rPermitsHistory',
                'description' => 'Activity trail of submitted requests, newest first.',
                'filters' => ['term', 'date_from', 'date_to', 'search'], 'date_label' => 'Activity',
                'columns' => self::cols([['created_at', 'When', 'datetime'], ['permit_reference', 'Reference'], ['activity_title', 'Activity'],
                    ['action_type', 'Action'], ['action_description', 'Details'], ['user_name', 'By']]),
            ],

            /* ---------------- H. Student Concerns ---------------- */
            'concerns.summary' => [
                'category' => 'concerns', 'label' => 'Student Concern Summary', 'method' => 'rConcernsSummary',
                'description' => 'Overall counts and a breakdown by priority.',
                'filters' => ['term', 'category', 'date_from', 'date_to'], 'date_label' => 'Submitted',
                'enums' => ['category' => $concernCat],
                'columns' => self::cols([['priority', 'Priority', 'status', $concernPrio], ['total', 'Concerns', 'int'], ['active', 'Still open', 'int'],
                    ['resolved', 'Resolved', 'int'], ['closed', 'Closed', 'int'], ['overdue', 'Overdue', 'int']]),
            ],
            'concerns.category' => [
                'category' => 'concerns', 'label' => 'Concern Category Report', 'method' => 'rConcernsCategory',
                'description' => 'Concerns per category with resolution times.',
                'filters' => ['term', 'status', 'date_from', 'date_to'], 'date_label' => 'Submitted', 'enums' => ['status' => $concern],
                'columns' => self::cols([['category', 'Category'], ['total', 'Concerns', 'int'], ['active', 'Still open', 'int'], ['resolved', 'Resolved', 'int'],
                    ['closed', 'Closed', 'int'], ['overdue', 'Overdue', 'int'], ['avg_days', 'Avg. days to resolve', 'decimal']]),
            ],
            'concerns.status' => [
                'category' => 'concerns', 'label' => 'Concern Status Report', 'method' => 'rConcernsStatus',
                'description' => 'Concerns by workflow status.',
                'filters' => ['term', 'category', 'date_from', 'date_to'], 'date_label' => 'Submitted', 'enums' => ['category' => $concernCat],
                'columns' => self::cols([['status', 'Status', 'status', $concern], ['total', 'Concerns', 'int'], ['share', 'Share of concerns', 'percent'],
                    ['overdue', 'Overdue', 'int'], ['avg_age', 'Avg. age (days)', 'decimal']]),
            ],
            'concerns.submissions' => [
                'category' => 'concerns', 'label' => 'Concern Submission Records', 'method' => 'rConcernsSubmissions',
                'description' => 'Ticket register. Confidential tickets hide the subject and requester unless you are a superadmin.',
                'filters' => ['term', 'category', 'status', 'priority', 'date_from', 'date_to', 'search'], 'date_label' => 'Submitted',
                'enums' => ['category' => $concernCat, 'status' => $concern, 'priority' => $concernPrio],
                'columns' => self::cols([['ticket_reference', 'Reference'], ['category', 'Category'], ['subject', 'Subject'], ['requester_name', 'Submitted by'],
                    ['priority', 'Priority', 'status', $concernPrio], ['status', 'Status', 'status', $concern], ['is_confidential', 'Confidential', 'yesno'],
                    ['assigned_name', 'Assigned to'], ['submitted_at', 'Submitted', 'datetime'], ['resolved_at', 'Resolved', 'datetime'], ['is_overdue', 'Overdue', 'yesno']]),
            ],

            /* ---------------- I. Duty Monitoring ---------------- */
            'duty.summary' => [
                'category' => 'duty', 'label' => 'Duty Monitoring Summary', 'method' => 'rDutySummary',
                'description' => 'Duty counts and attendance per officer.',
                'filters' => ['term', 'officer', 'category', 'date_from', 'date_to'], 'date_label' => 'Duty date', 'category_kind' => 'duty_cat',
                'columns' => self::cols([['person_name', 'Officer'], ['assigned', 'Duties', 'int'], ['present', 'Present', 'int'], ['late', 'Late', 'int'],
                    ['absent', 'Absent', 'int'], ['excused', 'Excused', 'int'], ['incomplete', 'Incomplete', 'int'],
                    ['not_recorded', 'Not recorded', 'int'], ['rate', 'Attendance rate', 'percent']]),
            ],
            'duty.attendance' => [
                'category' => 'duty', 'label' => 'Duty Attendance Records', 'method' => 'rDutyAttendance',
                'description' => 'One row per officer per duty, including duties with no attendance recorded yet.',
                'filters' => ['term', 'officer', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Duty date',
                'category_kind' => 'duty_cat', 'enums' => ['status' => $attendance],
                'columns' => self::cols([['duty_date', 'Duty date', 'date'], ['duty_title', 'Duty'], ['category_name', 'Category'], ['person_name', 'Officer'],
                    ['position_name', 'Position'], ['attendance', 'Attendance', 'status', $attendance], ['time_in', 'Time in', 'time'], ['time_out', 'Time out', 'time']]),
            ],
            'duty.accomplishments' => [
                'category' => 'duty', 'label' => 'Duty Accomplishment Report', 'method' => 'rDutyAccomplishments',
                'description' => 'Accomplishment reports submitted by officers.',
                'filters' => ['term', 'officer', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Duty date',
                'category_kind' => 'duty_cat', 'enums' => ['status' => $dutyReport],
                'columns' => self::cols([['duty_date', 'Duty date', 'date'], ['duty_title', 'Duty'], ['person_name', 'Officer'],
                    ['report_status', 'Report status', 'status', $dutyReport], ['submitted_at', 'Submitted', 'datetime'],
                    ['reviewer_name', 'Reviewed by'], ['accomplishment', 'Accomplishment (first 300 characters)']]),
            ],
            'duty.daterange' => [
                'category' => 'duty', 'label' => 'Duty Records by Date Range', 'method' => 'rDutyRange',
                'description' => 'Duty schedules that fall within a chosen period.',
                'filters' => ['date_from', 'date_to', 'term', 'category', 'status', 'search'], 'required' => ['date_from', 'date_to'],
                'date_label' => 'Duty date', 'category_kind' => 'duty_cat', 'enums' => ['status' => $dutyStatus],
                'columns' => self::cols([['duty_date', 'Date', 'date'], ['duty_title', 'Duty'], ['category_name', 'Category'], ['term_name', 'Term'],
                    ['start_time', 'Start', 'time'], ['end_time', 'End', 'time'], ['venue', 'Venue'], ['duty_status', 'Status', 'status', $dutyStatus],
                    ['assigned', 'Assigned officers', 'int'], ['attended', 'Present or late', 'int'], ['reports', 'Reports filed', 'int']]),
            ],

            /* ---------------- J. Elections ---------------- */
            'elections.summary' => [
                'category' => 'elections', 'label' => 'Election Summary', 'method' => 'rElectionsSummary',
                'description' => 'Elections with status, schedule, candidates and turnout.',
                'filters' => ['term', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Voting starts', 'enums' => ['status' => $election],
                'columns' => self::cols([['election_title', 'Election'], ['election_type', 'Type'], ['term_name', 'Term'], ['status', 'Status', 'status', $election],
                    ['start_datetime', 'Voting opens', 'datetime'], ['end_datetime', 'Voting closes', 'datetime'], ['positions', 'Positions', 'int'],
                    ['candidates', 'Approved candidates', 'int'], ['eligible', 'Eligible voters', 'int'], ['voted', 'Voted', 'int'],
                    ['turnout', 'Turnout', 'percent'], ['results_published', 'Results published', 'yesno']]),
            ],
            'elections.participation' => [
                'category' => 'elections', 'label' => 'Election Participation Report', 'method' => 'rElectionsParticipation',
                'description' => 'Eligible voters, who participated and ballots cast. Counts only, never choices.',
                'filters' => ['election', 'term', 'status', 'date_from', 'date_to'], 'date_label' => 'Voting starts', 'enums' => ['status' => $election],
                'columns' => self::cols([['election_title', 'Election'], ['status', 'Status', 'status', $election], ['eligible', 'Eligible voters', 'int'],
                    ['excluded', 'Ineligible or revoked', 'int'], ['voted', 'Voted', 'int'], ['not_voted', 'Did not vote', 'int'],
                    ['ballots', 'Ballots cast', 'int'], ['turnout', 'Turnout', 'percent']]),
            ],
            'elections.results' => [
                'category' => 'elections', 'label' => 'Election Results Report', 'method' => 'rElectionsResults',
                'description' => 'Votes per candidate. Available only after the results are published.',
                'filters' => ['election'], 'required' => ['election'],
                'columns' => self::cols([['position_title', 'Position'], ['candidate', 'Candidate'], ['votes', 'Votes', 'int'],
                    ['percent', 'Share of ballots', 'percent'], ['outcome', 'Outcome']]),
            ],
            'elections.candidates' => [
                'category' => 'elections', 'label' => 'Candidate Summary', 'method' => 'rElectionsCandidates',
                'description' => 'Candidates and the state of their applications.',
                'filters' => ['election', 'term', 'status', 'search'], 'enums' => ['status' => $candidate],
                'columns' => self::cols([['election_title', 'Election'], ['position_title', 'Position'], ['candidate', 'Candidate'],
                    ['status', 'Application', 'status', $candidate], ['created_at', 'Applied', 'date'], ['reviewed_at', 'Reviewed', 'date']]),
            ],
            'elections.statistics' => [
                'category' => 'elections', 'label' => 'Voting Statistics', 'method' => 'rElectionsStatistics',
                'description' => 'Per-position totals. Vote and abstention totals appear only after results are published.',
                'filters' => ['election'], 'required' => ['election'],
                'columns' => self::cols([['position_title', 'Position'], ['max_winners', 'Seats', 'int'], ['applications', 'Applications', 'int'],
                    ['approved', 'Approved candidates', 'int'], ['votes_cast', 'Votes cast', 'int'], ['abstained', 'Ballots without a vote', 'int']]),
            ],

            /* ---------------- K. Surveys ---------------- */
            'surveys.summary' => [
                'category' => 'surveys', 'label' => 'Survey Summary', 'method' => 'rSurveysSummary',
                'description' => 'Surveys you can see, by category and status.',
                'filters' => ['term', 'category', 'date_from', 'date_to'], 'date_label' => 'Created', 'enums' => ['category' => $surveyCat],
                'columns' => self::cols([['category', 'Category'], ['total', 'Surveys', 'int'], ['draft', 'Draft', 'int'], ['published', 'Published', 'int'],
                    ['closed', 'Closed', 'int'], ['archived', 'Archived', 'int'], ['responses', 'Responses', 'int']]),
            ],
            'surveys.participation' => [
                'category' => 'surveys', 'label' => 'Survey Participation Report', 'method' => 'rSurveysParticipation',
                'description' => 'Responses per survey and the participation rate where it can be measured.',
                'filters' => ['term', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Created',
                'enums' => ['category' => $surveyCat, 'status' => $survey],
                'columns' => self::cols([['survey_title', 'Survey'], ['survey_category', 'Category'], ['status', 'Status', 'status', $survey],
                    ['is_anonymous', 'Anonymous', 'yesno'], ['questions', 'Questions', 'int'], ['responses', 'Responses', 'int'],
                    ['eligible', 'Eligible respondents', 'int'], ['rate', 'Participation rate', 'percent']]),
            ],
            'surveys.responses' => [
                'category' => 'surveys', 'label' => 'Survey Response Summary', 'method' => 'rSurveysResponses',
                'description' => 'Response totals per survey. Dates are shown only to the survey’s creator or a superadmin, and never for anonymous surveys with few responses.',
                'filters' => ['term', 'category', 'status', 'date_from', 'date_to', 'search'], 'date_label' => 'Created',
                'enums' => ['category' => $surveyCat, 'status' => $survey],
                'columns' => self::cols([['survey_title', 'Survey'], ['status', 'Status', 'status', $survey], ['is_anonymous', 'Anonymous', 'yesno'],
                    ['responses', 'Responses', 'int'], ['first_response', 'First response', 'date'], ['last_response', 'Latest response', 'date']]),
            ],
            'surveys.results' => [
                'category' => 'surveys', 'label' => 'Survey Results', 'method' => 'rSurveysResults',
                'description' => 'Aggregated answers per question. Only for the survey’s creator or a superadmin.',
                'filters' => ['survey'], 'required' => ['survey'],
                'columns' => self::cols([['n', '#', 'int'], ['question', 'Question'], ['type', 'Type'], ['answer', 'Answer / option'],
                    ['responses', 'Responses', 'int'], ['percent', 'Share of answers', 'percent']]),
            ],
            'surveys.questions' => [
                'category' => 'surveys', 'label' => 'Survey Question Analysis', 'method' => 'rSurveysQuestions',
                'description' => 'Response rate and leading answer for each question. Only for the survey’s creator or a superadmin.',
                'filters' => ['survey'], 'required' => ['survey'],
                'columns' => self::cols([['n', '#', 'int'], ['question', 'Question'], ['type', 'Type'], ['is_required', 'Required', 'yesno'],
                    ['answered', 'Answered', 'int'], ['rate', 'Response rate', 'percent'], ['top', 'Leading answer'], ['average', 'Average rating', 'decimal']]),
            ],
        ];

        foreach ($reports as &$r) {
            $r += ['roles' => $both, 'required' => [], 'enums' => [], 'category_kind' => null, 'date_label' => 'Date'];
        }
        unset($r);
        return $reports;
    }

    private static function eventCols(array $eventStatus): array
    {
        return [['event_title', 'Event'], ['category_name', 'Category'], ['term_name', 'Term'], ['start_date', 'Starts', 'date'],
                ['end_date', 'Ends', 'date'], ['start_time', 'From', 'time'], ['end_time', 'To', 'time'], ['venue', 'Venue'],
                ['organizers', 'Organizers', 'int'], ['status', 'Status', 'status', $eventStatus]];
    }

    public static function definition(string $key): ?array
    {
        return self::reports()[$key] ?? null;
    }

    /** Reports and sections visible to a role, for the report picker. */
    public function catalog(array $viewer): array
    {
        $reports = [];
        $used    = [];
        foreach (self::reports() as $key => $d) {
            if (!in_array($viewer['role'], $d['roles'], true)) {
                continue;
            }
            $used[$d['category']] = true;
            $reports[] = [
                'key' => $key, 'section' => $d['category'], 'label' => $d['label'], 'description' => $d['description'],
                'filters' => $d['filters'], 'required' => $d['required'], 'enums' => $d['enums'],
                'category_kind' => $d['category_kind'], 'date_label' => $d['date_label'],
            ];
        }
        $sections = [];
        foreach (self::SECTIONS as $k => $s) {
            if (isset($used[$k])) {
                $sections[] = ['key' => $k, 'label' => $s[0], 'icon' => $s[1]];
            }
        }
        return ['sections' => $sections, 'reports' => $reports, 'per_page_options' => self::PER_PAGE_OPTIONS];
    }

    /* ==================================================================
     * Filter validation
     * ================================================================ */

    /** Format validation only. Returns [clean, errors]. */
    public static function cleanFilters(array $def, array $raw): array
    {
        $clean = [];
        $errors = [];

        foreach ($def['filters'] as $name) {
            $v = $raw[$name] ?? '';
            if (is_array($v)) {
                continue;
            }
            $v = trim((string) $v);
            if ($v === '') {
                continue;
            }

            if ($name === 'date_from' || $name === 'date_to') {
                $d = DateTime::createFromFormat('Y-m-d', $v);
                if ($d && $d->format('Y-m-d') === $v) {
                    $clean[$name] = $v;
                } else {
                    $errors[$name] = 'Enter a valid date.';
                }
            } elseif (in_array($name, self::ID_FILTERS, true)) {
                if (ctype_digit($v) && (int) $v > 0 && strlen($v) < 10) {
                    $clean[$name] = (int) $v;
                } else {
                    $errors[$name] = 'Choose a valid option.';
                }
            } elseif ($name === 'category' && $def['category_kind'] !== null) {
                if (ctype_digit($v) && (int) $v > 0 && strlen($v) < 10) {
                    $clean[$name] = (int) $v;
                } else {
                    $errors[$name] = 'Choose a valid category.';
                }
            } elseif ($name === 'search') {
                $clean[$name] = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? ''), 0, 100);
            } else {
                // status, priority, access_level, org_type and text categories: must be an allowed value
                if (array_key_exists($v, $def['enums'][$name] ?? [])) {
                    $clean[$name] = $v;
                } else {
                    $errors[$name] = 'Choose a valid option.';
                }
            }
        }

        if (isset($clean['date_from'], $clean['date_to']) && $clean['date_from'] > $clean['date_to']) {
            $errors['date_to'] = 'The end date must not be before the start date.';
        }
        foreach ($def['required'] as $name) {
            if (!isset($clean[$name]) && !isset($errors[$name])) {
                $errors[$name] = 'This filter is required for this report.';
            }
        }
        return [$clean, $errors];
    }

    /** Checks that chosen ids exist. Returns field errors. */
    public function validateRefs(array $def, array $clean): array
    {
        $errors = [];
        foreach ($clean as $name => $value) {
            $kind = null;
            if (in_array($name, ['term', 'organization', 'position', 'role', 'event', 'election', 'survey'], true)) {
                $kind = $name;
            } elseif ($name === 'category' && $def['category_kind'] !== null) {
                $kind = $def['category_kind'];
            }

            try {
                if ($kind !== null) {
                    [$table, $idCol] = self::REFS[$kind];
                    $ok = $this->val("SELECT 1 FROM $table WHERE $idCol = :id", [':id' => $value]);
                    if (!$ok) {
                        $errors[$name] = 'That choice no longer exists.';
                    }
                } elseif ($name === 'officer') {
                    if (!$this->val('SELECT 1 FROM ssc_officers WHERE officer_id = :id', [':id' => $value])) {
                        $errors[$name] = 'That officer no longer exists.';
                    }
                }
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
                    throw $e;
                }
                $errors[$name] = 'That data source is not installed yet.';
            }
        }
        return $errors;
    }

    /** Human-readable [label, value] pairs for the report header. */
    public function describeFilters(array $def, array $clean): array
    {
        $out = [];
        $dl  = $def['date_label'];
        $labels = [
            'date_from' => $dl . ' from', 'date_to' => $dl . ' to', 'term' => 'Academic term', 'organization' => 'Organization',
            'officer' => 'Officer', 'position' => 'Position', 'role' => 'Role', 'event' => 'Event', 'election' => 'Election',
            'survey' => 'Survey', 'category' => 'Category', 'status' => 'Status', 'priority' => 'Priority',
            'access_level' => 'Access level', 'org_type' => 'Organization type', 'search' => 'Search',
        ];

        foreach ($clean as $name => $v) {
            $text = (string) $v;
            try {
                if (in_array($name, ['date_from', 'date_to'], true)) {
                    $text = date('M d, Y', strtotime($text));
                } elseif ($name === 'category' && $def['category_kind'] !== null) {
                    $text = $this->refLabel($def['category_kind'], (int) $v) ?? $text;
                } elseif (isset(self::REFS[$name])) {
                    $text = $this->refLabel($name, (int) $v) ?? $text;
                } elseif ($name === 'officer') {
                    $text = (string) ($this->val(
                        'SELECT ' . self::personName('p') . ' FROM ssc_officers o ' . self::personJoins('p', 'o') . ' WHERE o.officer_id = :id',
                        [':id' => $v]
                    ) ?: $text);
                } elseif (isset($def['enums'][$name][$v])) {
                    $text = (string) $def['enums'][$name][$v];
                }
            } catch (PDOException $e) {
                // keep the raw value if a lookup table is missing
            }
            $out[] = [$labels[$name] ?? $name, $text];
        }
        return $out;
    }

    private function refLabel(string $kind, int $id): ?string
    {
        [$table, $idCol, $labelCol] = self::REFS[$kind];
        $v = $this->val("SELECT $labelCol FROM $table WHERE $idCol = :id", [':id' => $id]);
        return $v === false || $v === null ? null : (string) $v;
    }

    /* ==================================================================
     * Running a report
     * ================================================================ */

    /**
     * @param array $f      clean filters from cleanFilters()
     * @param bool  $all    true for exports and printing: no paging, capped at EXPORT_LIMIT rows
     */
    public function run(string $key, array $f, array $viewer, int $page, int $perPage, bool $all): array
    {
        $def = self::definition($key);
        if ($def === null) {
            throw new ReportException('That report does not exist.', 404);
        }
        if (!in_array($viewer['role'], $def['roles'], true)) {
            throw new ReportException('Your role cannot open this report.', 403);
        }
        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 25;
        }

        try {
            $r = $this->{$def['method']}($f, $viewer, max(1, $page), $perPage, $all, $key);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1146) {
                throw new ReportException('The data this report reads from is not installed on this database yet.', 503);
            }
            throw $e;
        }

        $rows = $r['rows'];
        $pagination = $r['pagination'] ?? [
            'page' => 1, 'per_page' => max(1, count($rows)), 'total' => count($rows), 'total_pages' => 1,
        ];

        $termLabel = $r['term_label'] ?? null;
        if ($termLabel === null && isset($f['term'])) {
            $termLabel = $this->refLabel('term', (int) $f['term']);
        }

        return [
            'key'        => $key,
            'title'      => $def['label'],
            'section'    => self::SECTIONS[$def['category']][0],
            'columns'    => $def['columns'],
            'rows'       => $rows,
            'summary'    => $r['summary'] ?? [],
            'notes'      => $r['notes'] ?? [],
            'pagination' => $pagination,
            'term_label' => $termLabel,
        ];
    }

    /**
     * Turns raw rows into display strings (consistent dates, percents, yes/no, bytes).
     * Used for the on-screen table, print and PDF. Excel uses the raw rows.
     */
    public static function display(array $data): array
    {
        $rows = [];
        foreach ($data['rows'] as $row) {
            $out = [];
            foreach ($data['columns'] as $c) {
                $out[$c['key']] = self::formatValue($row[$c['key']] ?? null, $c);
            }
            $rows[] = $out;
        }
        $data['rows'] = $rows;

        foreach ($data['summary'] as &$s) {
            $s['display'] = self::formatValue($s['value'], ['type' => $s['type'] ?? 'int', 'map' => null]);
        }
        unset($s);
        return $data;
    }

    public static function formatValue($v, array $col): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        switch ($col['type']) {
            case 'int':
                return number_format((float) $v, 0);
            case 'decimal':
                return number_format((float) $v, 1);
            case 'percent':
                return number_format((float) $v, 1) . '%';
            case 'date':
                $t = strtotime((string) $v);
                return $t ? date('M d, Y', $t) : (string) $v;
            case 'datetime':
                $t = strtotime((string) $v);
                return $t ? date('M d, Y h:i A', $t) : (string) $v;
            case 'time':
                $t = strtotime((string) $v);
                return $t ? date('h:i A', $t) : (string) $v;
            case 'yesno':
                return (int) $v === 1 ? 'Yes' : 'No';
            case 'bytes':
                $b = (float) $v;
                foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
                    if ($b < 1024 || $unit === 'GB') {
                        return ($i === 0 ? number_format($b, 0) : number_format($b, 1)) . ' ' . $unit;
                    }
                    $b /= 1024;
                }
                return (string) $v;
            case 'status':
                $map = $col['map'] ?? [];
                return (string) ($map[$v] ?? ucfirst(str_replace('_', ' ', (string) $v)));
        }
        return (string) $v;
    }

    /* ==================================================================
     * Query helpers
     * ================================================================ */

    private function exec(string $sql, array $params): PDOStatement
    {
        $st = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $st->execute();
        return $st;
    }

    private function all(string $sql, array $params = []): array
    {
        return $this->exec($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $params = []): array
    {
        return $this->exec($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function val(string $sql, array $params = [])
    {
        return $this->exec($sql, $params)->fetchColumn();
    }

    /** Adds a value and returns its unique placeholder, so no name is ever reused. */
    private function bind(array &$p, $v): string
    {
        $n = ':p' . count($p);
        $p[$n] = $v;
        return $n;
    }

    private function whereSql(array $w): string
    {
        return $w ? ' WHERE ' . implode(' AND ', $w) : '';
    }

    private function dateRange(array $f, string $col, array &$w, array &$p): void
    {
        if (!empty($f['date_from'])) {
            $w[] = "DATE($col) >= " . $this->bind($p, $f['date_from']);
        }
        if (!empty($f['date_to'])) {
            $w[] = "DATE($col) <= " . $this->bind($p, $f['date_to']);
        }
    }

    /** For modules whose tables have no term column: the term's dates bound the record's date. */
    private function termByDate(array $f, string $col, array &$w, array &$p): void
    {
        if (empty($f['term'])) {
            return;
        }
        $a = $this->bind($p, $f['term']);
        $b = $this->bind($p, $f['term']);
        $w[] = "DATE($col) >= COALESCE((SELECT st.start_date FROM ssc_terms st WHERE st.term_id = $a), '0000-01-01')";
        $w[] = "DATE($col) <= COALESCE((SELECT st.end_date FROM ssc_terms st WHERE st.term_id = $b), '9999-12-31')";
    }

    private function search(array $f, array $exprs, array &$w, array &$p): void
    {
        $q = (string) ($f['search'] ?? '');
        if ($q === '') {
            return;
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $parts = [];
        foreach ($exprs as $e) {
            $parts[] = "$e LIKE " . $this->bind($p, $like);
        }
        $w[] = '(' . implode(' OR ', $parts) . ')';
    }

    private function eq(array $f, string $name, string $col, array &$w, array &$p): void
    {
        if (isset($f[$name])) {
            $w[] = "$col = " . $this->bind($p, $f[$name]);
        }
    }

    /**
     * Paged list. $s: select, from, where[], params, order, group?, summary? [[label, expr, type?]].
     * Counts come from the same FROM and WHERE, so paging and cards always agree with the rows.
     */
    private function listing(array $s, int $page, int $perPage, bool $all): array
    {
        $where = $this->whereSql($s['where'] ?? []);
        $p     = $s['params'] ?? [];
        $group = !empty($s['group']) ? ' GROUP BY ' . $s['group'] : '';

        $total = !empty($s['group'])
            ? (int) $this->val("SELECT COUNT(*) FROM (SELECT 1 FROM {$s['from']}$where$group) c", $p)
            : (int) $this->val("SELECT COUNT(*) FROM {$s['from']}$where", $p);

        if ($all) {
            $limit = self::EXPORT_LIMIT;
            $page  = 1;
            $pages = 1;
        } else {
            $limit = $perPage;
            $pages = max(1, (int) ceil($total / $perPage));
            $page  = min($page, $pages);
        }
        $offset = ($page - 1) * $limit;

        // 'select_params' belong to subqueries inside the SELECT list only, so counts and cards never see them.
        $rows = $this->all("SELECT {$s['select']} FROM {$s['from']}$where$group ORDER BY {$s['order']} LIMIT $limit OFFSET $offset", $p + ($s['select_params'] ?? []));

        $summary = [];
        if (!empty($s['summary'])) {
            $parts = [];
            foreach ($s['summary'] as $i => $d) {
                $parts[] = "{$d[1]} AS s$i";
            }
            $r = $this->one('SELECT ' . implode(', ', $parts) . " FROM {$s['from']}$where", $p);
            foreach ($s['summary'] as $i => $d) {
                $summary[] = ['label' => $d[0], 'value' => ($r["s$i"] ?? 0) + 0, 'type' => $d[2] ?? 'int'];
            }
        }

        $notes = [];
        if ($all && $total > self::EXPORT_LIMIT) {
            $notes[] = 'Only the first ' . number_format(self::EXPORT_LIMIT) . ' of ' . number_format($total)
                . ' matching records are included. Narrow the filters to see the rest.';
        }

        return [
            'rows' => $rows, 'summary' => $summary, 'notes' => $notes,
            'pagination' => ['page' => $page, 'per_page' => $all ? max(1, count($rows)) : $perPage, 'total' => $total, 'total_pages' => $pages],
        ];
    }

    private static function ints(array $row, array $keys): array
    {
        foreach ($keys as $k) {
            $row[$k] = (int) ($row[$k] ?? 0);
        }
        return $row;
    }

    private static function share(array $rows, string $of = 'total'): array
    {
        $sum = array_sum(array_column($rows, $of));
        foreach ($rows as &$r) {
            $r['share'] = $sum > 0 ? round($r[$of] / $sum * 100, 1) : 0;
        }
        unset($r);
        return $rows;
    }

    /* ---- name resolution (aliases are fixed strings in this file, never input) ---- */

    private static function userJoins(string $a, string $col): string
    {
        return " LEFT JOIN ssc_users u_$a ON u_$a.user_id = $col
        LEFT JOIN ssc_officers o_$a ON o_$a.officer_id = u_$a.officer_id
        LEFT JOIN em_employees emp_$a ON emp_$a.employee_id = o_$a.employee_id
        LEFT JOIN enr_students stu_$a ON stu_$a.student_number = o_$a.student_number
        LEFT JOIN enr_applicants app_$a ON app_$a.applicant_id = stu_$a.applicant_id
        LEFT JOIN ssc_roles rl_$a ON rl_$a.role_id = u_$a.role_id";
    }

    /** Like userName() but NULL (shown as a dash) when the user column itself is empty, e.g. an unassigned ticket. */
    private static function userNameIf(string $a, string $col): string
    {
        return "CASE WHEN $col IS NULL THEN NULL ELSE " . self::userName($a) . ' END';
    }

    private static function userName(string $a): string
    {
        return "COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', emp_$a.first_name, emp_$a.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', app_$a.first_name, app_$a.surname)), ''),
            rl_$a.role_name, 'Unknown')";
    }

    /** $t is an alias of a table that has employee_id and student_number (officers, org members). */
    private static function personJoins(string $a, string $t): string
    {
        return " LEFT JOIN em_employees emp_$a ON emp_$a.employee_id = $t.employee_id
        LEFT JOIN enr_students stu_$a ON stu_$a.student_number = $t.student_number
        LEFT JOIN enr_applicants app_$a ON app_$a.applicant_id = stu_$a.applicant_id";
    }

    private static function personName(string $a): string
    {
        return "COALESCE(
            NULLIF(TRIM(CONCAT_WS(' ', emp_$a.first_name, emp_$a.last_name)), ''),
            NULLIF(TRIM(CONCAT_WS(' ', app_$a.first_name, app_$a.surname)), ''), 'Unknown')";
    }

    private static function personRef(string $a, string $t): string
    {
        return "COALESCE($t.student_number, emp_$a.employee_code)";
    }

    private static function personType(string $t): string
    {
        return "CASE WHEN $t.student_number IS NOT NULL THEN 'Student' WHEN $t.employee_id IS NOT NULL THEN 'Employee' ELSE NULL END";
    }

    public function userName2(int $userId): string
    {
        $v = $this->val('SELECT ' . self::userName('n') . ' FROM ssc_users au' . self::userJoins('n', 'au.user_id') . ' WHERE au.user_id = :id', [':id' => $userId]);
        return $v ? (string) $v : 'Unknown';
    }

    private function currentTermId(): ?int
    {
        $id = $this->val("SELECT term_id FROM ssc_terms ORDER BY (status = 'active') DESC, start_date DESC, term_id DESC LIMIT 1");
        return $id === false || $id === null ? null : (int) $id;
    }

    /* ==================================================================
     * A. User Management
     * ================================================================ */

    private function rUsersSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->dateRange($f, 'u.created_at', $w, $p);
        $wh = $this->whereSql($w);

        $s = $this->one("SELECT COUNT(*) AS total,
                COALESCE(SUM(u.status = 'active'), 0) AS active, COALESCE(SUM(u.status = 'inactive'), 0) AS inactive,
                COALESCE(SUM(u.status = 'suspended'), 0) AS suspended, COALESCE(SUM(" . self::LOCKED . "), 0) AS locked,
                COALESCE(SUM(u.last_login_at IS NULL), 0) AS never
            FROM ssc_users u$wh", $p);

        $rows = $this->all("SELECT COALESCE(r.role_name, 'No role') AS role, COUNT(*) AS total,
                COALESCE(SUM(u.status = 'active'), 0) AS active, COALESCE(SUM(u.status = 'inactive'), 0) AS inactive,
                COALESCE(SUM(u.status = 'suspended'), 0) AS suspended
            FROM ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id$wh
            GROUP BY r.role_id, r.role_name ORDER BY total DESC, role ASC", $p);
        $rows = self::share(array_map(fn($r) => self::ints($r, ['total', 'active', 'inactive', 'suspended']), $rows));

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Total accounts', 'value' => (int) $s['total']], ['label' => 'Active', 'value' => (int) $s['active']],
            ['label' => 'Inactive', 'value' => (int) $s['inactive']], ['label' => 'Suspended', 'value' => (int) $s['suspended']],
            ['label' => 'Locked now', 'value' => (int) $s['locked']], ['label' => 'Never signed in', 'value' => (int) $s['never']],
        ]];
    }

    private function userFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'role', 'u.role_id', $w, $p);
        if (isset($f['status'])) {
            $w[] = $f['status'] === 'locked' ? self::LOCKED : 'u.status = ' . $this->bind($p, $f['status']);
        }
    }

    private function rUsersListing(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->userFilters($f, $w, $p);
        $this->dateRange($f, 'u.created_at', $w, $p);
        $this->search($f, [self::userName('n')], $w, $p);

        return $this->listing([
            'select' => 'u.user_id, ' . self::userName('n') . " AS person_name, COALESCE(r.role_name, 'No role') AS role, u.status, u.created_at,
                " . self::userNameIf('cb', 'u.created_by') . " AS created_by_name, u.last_login_at",
            'from' => 'ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id' . self::userJoins('n', 'u.user_id') . self::userJoins('cb', 'u.created_by'),
            'where' => $w, 'params' => $p, 'order' => 'person_name ASC, u.user_id ASC',
            'summary' => [['Accounts', 'COUNT(*)'], ['Active', "COALESCE(SUM(u.status = 'active'), 0)"],
                ['Inactive', "COALESCE(SUM(u.status = 'inactive'), 0)"], ['Suspended', "COALESCE(SUM(u.status = 'suspended'), 0)"]],
        ], $page, $pp, $all);
    }

    private function rUsersStatus(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->userFilters($f, $w, $p);
        $this->search($f, [self::userName('n')], $w, $p);

        return $this->listing([
            'select' => 'u.user_id, ' . self::userName('n') . " AS person_name, COALESCE(r.role_name, 'No role') AS role, u.status,
                u.failed_attempts, " . self::LOCKED . ' AS is_locked, CASE WHEN ' . self::LOCKED . ' THEN u.locked_until END AS locked_until, u.last_login_at',
            'from' => 'ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id' . self::userJoins('n', 'u.user_id'),
            'where' => $w, 'params' => $p, 'order' => "(u.status = 'active') ASC, person_name ASC, u.user_id ASC",
            'summary' => [['Active', "COALESCE(SUM(u.status = 'active'), 0)"], ['Inactive', "COALESCE(SUM(u.status = 'inactive'), 0)"],
                ['Suspended', "COALESCE(SUM(u.status = 'suspended'), 0)"], ['Locked now', 'COALESCE(SUM(' . self::LOCKED . '), 0)']],
        ], $page, $pp, $all);
    }

    private function rUsersActivity(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'role', 'u.role_id', $w, $p);
        $this->dateRange($f, 'u.last_login_at', $w, $p);
        $this->search($f, [self::userName('n')], $w, $p);

        return $this->listing([
            'select' => 'u.user_id, ' . self::userName('n') . " AS person_name, COALESCE(r.role_name, 'No role') AS role, u.status, u.last_login_at,
                CASE WHEN u.last_login_at IS NULL THEN NULL ELSE DATEDIFF(CURDATE(), DATE(u.last_login_at)) END AS days_since,
                u.failed_attempts, u.password_changed_at",
            'from' => 'ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id' . self::userJoins('n', 'u.user_id'),
            'where' => $w, 'params' => $p, 'order' => 'u.last_login_at IS NULL ASC, u.last_login_at DESC, u.user_id ASC',
            'summary' => [['Accounts', 'COUNT(*)'], ['Signed in last 7 days', 'COALESCE(SUM(u.last_login_at >= NOW() - INTERVAL 7 DAY), 0)'],
                ['Signed in last 30 days', 'COALESCE(SUM(u.last_login_at >= NOW() - INTERVAL 30 DAY), 0)'],
                ['Never signed in', 'COALESCE(SUM(u.last_login_at IS NULL), 0)']],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * B. Officer Directory
     * ================================================================ */

    private function officerFrom(): string
    {
        return 'ssc_officers o LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id
            LEFT JOIN ssc_terms t ON t.term_id = o.term_id' . self::personJoins('p', 'o');
    }

    private function rOfficersDirectory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'term', 'o.term_id', $w, $p);
        $this->eq($f, 'position', 'o.position_id', $w, $p);
        $this->eq($f, 'status', 'o.officer_status', $w, $p);
        $this->search($f, [self::personName('p'), self::personRef('p', 'o'), 'sp.position_name'], $w, $p);

        return $this->listing([
            'select' => 'o.officer_id, ' . self::personName('p') . ' AS person_name, ' . self::personRef('p', 'o') . ' AS ref, '
                . self::personType('o') . ' AS person_type, sp.position_name, t.term_name, o.officer_status, o.publish_status,
                o.contact_email, o.contact_number',
            'from' => $this->officerFrom(), 'where' => $w, 'params' => $p,
            'order' => 't.start_date DESC, o.term_id DESC, o.position_id ASC, person_name ASC, o.officer_id ASC',
            'summary' => [['Officer records', 'COUNT(*)'], ['Active', "COALESCE(SUM(o.officer_status = 'active'), 0)"],
                ['Inactive', "COALESCE(SUM(o.officer_status = 'inactive'), 0)"]],
        ], $page, $pp, $all);
    }

    private const PERSON_KEY = "COALESCE(o.student_number, CONCAT('E', o.employee_id))";

    private function rOfficersSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'term', 'o.term_id', $w, $p);
        $wh = $this->whereSql($w);

        $rows = $this->all("SELECT COALESCE(t.term_name, 'No term') AS term_name, COUNT(*) AS total,
                COALESCE(SUM(o.officer_status = 'active'), 0) AS active, COALESCE(SUM(o.officer_status = 'inactive'), 0) AS inactive,
                COUNT(DISTINCT " . self::PERSON_KEY . ") AS people, COALESCE(SUM(o.publish_status = 'published'), 0) AS published
            FROM ssc_officers o LEFT JOIN ssc_terms t ON t.term_id = o.term_id$wh
            GROUP BY o.term_id, t.term_name, t.start_date ORDER BY t.start_date DESC, o.term_id DESC", $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'active', 'inactive', 'people', 'published']), $rows);

        $s = $this->one("SELECT COUNT(*) AS total, COALESCE(SUM(o.officer_status = 'active'), 0) AS active,
                COALESCE(SUM(o.officer_status = 'inactive'), 0) AS inactive, COUNT(DISTINCT " . self::PERSON_KEY . ") AS people
            FROM ssc_officers o$wh", $p);

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Officer records', 'value' => (int) $s['total']], ['label' => 'Active', 'value' => (int) $s['active']],
            ['label' => 'Inactive', 'value' => (int) $s['inactive']], ['label' => 'Distinct people', 'value' => (int) $s['people']],
        ]];
    }

    private function rOfficersPosition(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'term', 'o.term_id', $w, $p);
        $this->eq($f, 'status', 'o.officer_status', $w, $p);

        $rows = $this->all("SELECT COALESCE(sp.position_name, 'No position') AS position_name, COUNT(*) AS total,
                COALESCE(SUM(o.officer_status = 'active'), 0) AS active, COALESCE(SUM(o.officer_status = 'inactive'), 0) AS inactive
            FROM ssc_officers o LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id" . $this->whereSql($w) . '
            GROUP BY o.position_id, sp.position_name ORDER BY total DESC, position_name ASC', $p);
        $rows = self::share(array_map(fn($r) => self::ints($r, ['total', 'active', 'inactive']), $rows));

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Officer records', 'value' => array_sum(array_column($rows, 'total'))],
            ['label' => 'Positions in use', 'value' => count($rows)],
        ]];
    }

    private function rOfficersHistory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = ['(o.student_number IS NOT NULL OR o.employee_id IS NOT NULL)']; $p = [];
        // A term or position filter keeps people who match it, but their whole history is still listed.
        if (isset($f['term'])) {
            $w[] = 'EXISTS (SELECT 1 FROM ssc_officers x WHERE x.term_id = ' . $this->bind($p, $f['term'])
                . ' AND ((o.student_number IS NOT NULL AND x.student_number = o.student_number) OR (o.employee_id IS NOT NULL AND x.employee_id = o.employee_id)))';
        }
        if (isset($f['position'])) {
            $w[] = 'EXISTS (SELECT 1 FROM ssc_officers x WHERE x.position_id = ' . $this->bind($p, $f['position'])
                . ' AND ((o.student_number IS NOT NULL AND x.student_number = o.student_number) OR (o.employee_id IS NOT NULL AND x.employee_id = o.employee_id)))';
        }
        $this->search($f, [self::personName('p'), self::personRef('p', 'o')], $w, $p);

        return $this->listing([
            'select' => 'MAX(' . self::personName('p') . ') AS person_name, MAX(' . self::personRef('p', 'o') . ') AS ref, MAX(' . self::personType('o') . ') AS person_type,
                COUNT(DISTINCT o.term_id) AS terms_served,
                GROUP_CONCAT(DISTINCT CONCAT(COALESCE(sp.position_name, \'No position\'), \' (\', COALESCE(t.term_name, \'no term\'), \')\') ORDER BY t.start_date SEPARATOR \'; \') AS positions_held,
                (SELECT t2.term_name FROM ssc_officers o2 JOIN ssc_terms t2 ON t2.term_id = o2.term_id
                  WHERE (o.student_number IS NOT NULL AND o2.student_number = o.student_number) OR (o.employee_id IS NOT NULL AND o2.employee_id = o.employee_id)
                  ORDER BY t2.start_date ASC LIMIT 1) AS first_term',
            'from' => $this->officerFrom(), 'where' => $w, 'params' => $p, 'group' => self::PERSON_KEY,
            'order' => 'person_name ASC',
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * C. Organization Management
     * ================================================================ */

    private function orgTerm(array $f): ?int
    {
        return $f['term'] ?? $this->currentTermId();
    }

    private function orgTermNote(?int $term): array
    {
        $name = $term === null ? null : $this->refLabel('term', $term);
        return $name === null ? [] : ['Member and officer counts are for ' . $name . '.'];
    }

    private function rOrgDirectory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $term = $this->orgTerm($f);
        $w = []; $p = [];
        $t1 = ':t1';
        $t2 = ':t2';
        $this->eq($f, 'org_type', 'o.organization_type', $w, $p);
        $this->eq($f, 'status', 'o.organization_status', $w, $p);
        $this->search($f, ['o.organization_name', 'o.organization_code'], $w, $p);

        $r = $this->listing([
            'select' => "o.organization_id, o.organization_code, o.organization_name, o.organization_type, o.organization_status, o.created_at,
                (SELECT COUNT(*) FROM ssc_organization_members m WHERE m.organization_id = o.organization_id AND m.term_id = $t1 AND m.membership_status = 'active') AS member_count,
                (SELECT COUNT(*) FROM ssc_organization_officers f JOIN ssc_organization_members m2 ON m2.member_id = f.member_id AND m2.organization_id = f.organization_id
                  WHERE f.organization_id = o.organization_id AND m2.term_id = $t2 AND f.assignment_status = 'active') AS officer_count,
                (SELECT COUNT(*) FROM ssc_organization_positions pp WHERE pp.organization_id = o.organization_id AND pp.position_status = 'active') AS position_count",
            'from' => 'ssc_organizations o', 'where' => $w, 'params' => $p, 'select_params' => [':t1' => $term, ':t2' => $term],
            'order' => 'o.organization_status ASC, o.organization_name ASC',
            'summary' => [['Organizations', 'COUNT(*)'], ['Active', "COALESCE(SUM(o.organization_status = 'active'), 0)"],
                ['Inactive', "COALESCE(SUM(o.organization_status = 'inactive'), 0)"]],
        ], $page, $pp, $all);
        $r['notes'] = array_merge($r['notes'], $this->orgTermNote($term));
        $r['term_label'] = $term === null ? null : $this->refLabel('term', $term);
        return $r;
    }

    private function rOrgMembership(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'organization', 'm.organization_id', $w, $p);
        $this->eq($f, 'term', 'm.term_id', $w, $p);
        $this->eq($f, 'status', 'm.membership_status', $w, $p);
        $this->search($f, [self::personName('p'), self::personRef('p', 'm'), 'o.organization_name'], $w, $p);

        return $this->listing([
            'select' => 'm.member_id, o.organization_name, ' . self::personName('p') . ' AS person_name, ' . self::personRef('p', 'm') . ' AS ref, '
                . self::personType('m') . " AS person_type, t.term_name, m.membership_status, m.start_date, m.end_date,
                (SELECT GROUP_CONCAT(pp.position_name ORDER BY pp.display_order SEPARATOR ', ') FROM ssc_organization_officers ff
                   JOIN ssc_organization_positions pp ON pp.org_position_id = ff.org_position_id
                  WHERE ff.member_id = m.member_id AND ff.assignment_status = 'active') AS positions",
            'from' => 'ssc_organization_members m JOIN ssc_organizations o ON o.organization_id = m.organization_id LEFT JOIN ssc_terms t ON t.term_id = m.term_id'
                . self::personJoins('p', 'm'),
            'where' => $w, 'params' => $p, 'order' => 'o.organization_name ASC, t.start_date DESC, m.term_id DESC, person_name ASC, m.member_id ASC',
            'summary' => [['Memberships', 'COUNT(*)'], ['Active', "COALESCE(SUM(m.membership_status = 'active'), 0)"],
                ['Inactive', "COALESCE(SUM(m.membership_status = 'inactive'), 0)"], ['Organizations', 'COUNT(DISTINCT m.organization_id)']],
        ], $page, $pp, $all);
    }

    private function rOrgOfficers(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'organization', 'f.organization_id', $w, $p);
        $this->eq($f, 'term', 'm.term_id', $w, $p);
        $this->eq($f, 'status', 'f.assignment_status', $w, $p);
        $this->search($f, [self::personName('p'), self::personRef('p', 'm'), 'pos.position_name', 'o.organization_name'], $w, $p);

        return $this->listing([
            'select' => 'f.assignment_id, o.organization_name, pos.position_name, ' . self::personName('p') . ' AS person_name, ' . self::personRef('p', 'm') . ' AS ref,
                t.term_name, f.assignment_status, f.start_date, f.end_date',
            'from' => 'ssc_organization_officers f
                JOIN ssc_organization_members m ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                JOIN ssc_organization_positions pos ON pos.org_position_id = f.org_position_id
                JOIN ssc_organizations o ON o.organization_id = f.organization_id
                LEFT JOIN ssc_terms t ON t.term_id = m.term_id' . self::personJoins('p', 'm'),
            'where' => $w, 'params' => $p, 'order' => 'o.organization_name ASC, t.start_date DESC, m.term_id DESC, pos.display_order ASC, person_name ASC, f.assignment_id ASC',
            'summary' => [['Assignments', 'COUNT(*)'], ['Active', "COALESCE(SUM(f.assignment_status = 'active'), 0)"],
                ['Ended', "COALESCE(SUM(f.assignment_status = 'ended'), 0)"]],
        ], $page, $pp, $all);
    }

    /** Organizations grouped by $groupExpr, with pre-aggregated member and officer counts so nothing is double counted. */
    private function orgAggregate(string $groupExpr, ?int $term): array
    {
        $p = [];
        $t1 = $this->bind($p, $term);
        $t2 = $this->bind($p, $term);
        return $this->all("SELECT $groupExpr AS group_name, COUNT(*) AS total,
                COALESCE(SUM(o.organization_status = 'active'), 0) AS active, COALESCE(SUM(o.organization_status = 'inactive'), 0) AS inactive,
                COALESCE(SUM(mc.cnt), 0) AS members, COALESCE(SUM(oc.cnt), 0) AS officers
            FROM ssc_organizations o
            LEFT JOIN (SELECT organization_id, COUNT(*) AS cnt FROM ssc_organization_members
                        WHERE term_id = $t1 AND membership_status = 'active' GROUP BY organization_id) mc ON mc.organization_id = o.organization_id
            LEFT JOIN (SELECT f.organization_id, COUNT(*) AS cnt FROM ssc_organization_officers f
                        JOIN ssc_organization_members m ON m.member_id = f.member_id AND m.organization_id = f.organization_id
                        WHERE m.term_id = $t2 AND f.assignment_status = 'active' GROUP BY f.organization_id) oc ON oc.organization_id = o.organization_id
            GROUP BY group_name ORDER BY total DESC, group_name ASC", $p);
    }

    private function rOrgSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $term = $this->orgTerm($f);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'active', 'inactive', 'members', 'officers']),
            $this->orgAggregate('o.organization_type', $term));
        return ['rows' => $rows, 'term_label' => $term === null ? null : $this->refLabel('term', $term), 'notes' => $this->orgTermNote($term),
            'summary' => [
                ['label' => 'Organizations', 'value' => array_sum(array_column($rows, 'total'))],
                ['label' => 'Active', 'value' => array_sum(array_column($rows, 'active'))],
                ['label' => 'Inactive', 'value' => array_sum(array_column($rows, 'inactive'))],
                ['label' => 'Active members', 'value' => array_sum(array_column($rows, 'members'))],
                ['label' => 'Active officers', 'value' => array_sum(array_column($rows, 'officers'))],
            ]];
    }

    private function rOrgStatus(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $term = $this->orgTerm($f);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'active', 'inactive', 'members', 'officers']),
            $this->orgAggregate("CASE o.organization_status WHEN 'active' THEN 'Active' ELSE 'Inactive' END", $term));
        $rows = self::share($rows);
        return ['rows' => $rows, 'term_label' => $term === null ? null : $this->refLabel('term', $term), 'notes' => $this->orgTermNote($term),
            'summary' => [['label' => 'Organizations', 'value' => array_sum(array_column($rows, 'total'))]]];
    }

    /* ==================================================================
     * D. Event Management
     * ================================================================ */

    private function eventFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'term', 'e.term_id', $w, $p);
        $this->eq($f, 'category', 'e.category_id', $w, $p);
        if (isset($f['status'])) {
            $w[] = '(' . self::EVENT_STATUS . ') = ' . $this->bind($p, $f['status']);
        }
        if (!empty($f['date_from'])) {
            $w[] = 'e.end_date >= ' . $this->bind($p, $f['date_from']);
        }
        if (!empty($f['date_to'])) {
            $w[] = 'e.start_date <= ' . $this->bind($p, $f['date_to']);
        }
    }

    private function rEventsListing(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eventFilters($f, $w, $p);
        $this->search($f, ['e.event_title', 'e.venue'], $w, $p);

        $sum = fn(string $s) => 'COALESCE(SUM((' . self::EVENT_STATUS . ") = '$s'), 0)";
        return $this->listing([
            'select' => 'e.event_id, e.event_title, c.category_name, t.term_name, e.start_date, e.end_date, e.start_time, e.end_time, e.venue,
                (SELECT COUNT(*) FROM ssc_event_organizers eo WHERE eo.event_id = e.event_id) AS organizers, (' . self::EVENT_STATUS . ') AS status',
            'from' => 'ssc_events e LEFT JOIN ssc_event_categories c ON c.category_id = e.category_id LEFT JOIN ssc_terms t ON t.term_id = e.term_id',
            'where' => $w, 'params' => $p, 'order' => 'e.start_date DESC, e.start_time DESC, e.event_id DESC',
            'summary' => [['Events', 'COUNT(*)'], ['Upcoming', $sum('upcoming')], ['Ongoing', $sum('ongoing')],
                ['Completed', $sum('completed')], ['Cancelled', $sum('cancelled')], ['Draft', $sum('draft')]],
        ], $page, $pp, $all);
    }

    private function rEventsSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eventFilters($f, $w, $p);

        $inner = 'SELECT e.event_id, e.category_id, (' . self::EVENT_STATUS . ') AS ev FROM ssc_events e' . $this->whereSql($w);
        $rows = $this->all("SELECT COALESCE(c.category_name, 'Uncategorized') AS category_name, COUNT(*) AS total,
                COALESCE(SUM(x.ev = 'draft'), 0) AS draft, COALESCE(SUM(x.ev = 'upcoming'), 0) AS upcoming, COALESCE(SUM(x.ev = 'ongoing'), 0) AS ongoing,
                COALESCE(SUM(x.ev = 'ended'), 0) AS ended, COALESCE(SUM(x.ev = 'completed'), 0) AS completed, COALESCE(SUM(x.ev = 'cancelled'), 0) AS cancelled
            FROM ($inner) x LEFT JOIN ssc_event_categories c ON c.category_id = x.category_id
            GROUP BY x.category_id, c.category_name ORDER BY total DESC, category_name ASC", $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'draft', 'upcoming', 'ongoing', 'ended', 'completed', 'cancelled']), $rows);

        $cards = [['Total events', 'total'], ['Upcoming', 'upcoming'], ['Ongoing', 'ongoing'], ['Completed', 'completed'], ['Cancelled', 'cancelled'], ['Draft', 'draft']];
        $summary = [];
        foreach ($cards as $c) {
            $summary[] = ['label' => $c[0], 'value' => array_sum(array_column($rows, $c[1]))];
        }
        return ['rows' => $rows, 'summary' => $summary];
    }

    private function rEventsSchedule(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'event', 'e.event_id', $w, $p);
        $this->eventFilters($f, $w, $p);
        $this->search($f, ['s.activity_title', 'e.event_title', 's.assigned_person'], $w, $p);

        return $this->listing([
            'select' => 's.schedule_id, e.event_title, e.start_date AS event_date, s.activity_title, s.start_time, s.end_time, s.assigned_person, (' . self::EVENT_STATUS . ') AS event_status',
            'from' => 'ssc_event_schedules s JOIN ssc_events e ON e.event_id = s.event_id',
            'where' => $w, 'params' => $p, 'order' => 'e.start_date DESC, e.event_id DESC, s.display_order ASC, s.start_time ASC, s.schedule_id ASC',
            'summary' => [['Scheduled activities', 'COUNT(*)'], ['Events', 'COUNT(DISTINCT e.event_id)']],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * E. Task Management
     * ================================================================ */

    private function taskFrom(): string
    {
        return 'ssc_tasks tk LEFT JOIN ssc_task_categories c ON c.category_id = tk.category_id LEFT JOIN ssc_terms t ON t.term_id = tk.term_id';
    }

    private function taskFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'term', 'tk.term_id', $w, $p);
        $this->eq($f, 'category', 'tk.category_id', $w, $p);
        $this->eq($f, 'priority', 'tk.priority', $w, $p);
        if (isset($f['status'])) {
            $w[] = $f['status'] === 'overdue' ? self::TASK_OVERDUE : 'tk.task_status = ' . $this->bind($p, $f['status']);
        }
    }

    private function rTasksListing(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->taskFilters($f, $w, $p);
        $this->dateRange($f, 'tk.due_date', $w, $p);
        $this->search($f, ['tk.task_title'], $w, $p);

        return $this->listing([
            'select' => 'tk.task_id, tk.task_title, c.category_name, t.term_name, tk.priority, tk.task_status, tk.start_date, tk.due_date, ' . self::TASK_OVERDUE . ' AS is_overdue,
                (SELECT COUNT(*) FROM ssc_task_assignments a WHERE a.task_id = tk.task_id) AS assignees,
                (SELECT COUNT(*) FROM ssc_task_assignments a2 WHERE a2.task_id = tk.task_id AND a2.assignment_status = \'completed\') AS done',
            'from' => $this->taskFrom(), 'where' => $w, 'params' => $p, 'order' => 'tk.due_date DESC, tk.task_id DESC',
            'summary' => [['Tasks', 'COUNT(*)'], ['Pending', "COALESCE(SUM(tk.task_status = 'pending'), 0)"], ['In progress', "COALESCE(SUM(tk.task_status = 'in_progress'), 0)"],
                ['Completed', "COALESCE(SUM(tk.task_status = 'completed'), 0)"], ['Overdue', 'COALESCE(SUM(' . self::TASK_OVERDUE . '), 0)']],
        ], $page, $pp, $all);
    }

    private function rTasksSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->taskFilters($f, $w, $p);
        $this->dateRange($f, 'tk.due_date', $w, $p);

        $rows = $this->all("SELECT COALESCE(c.category_name, 'Uncategorized') AS category_name, COUNT(*) AS total,
                COALESCE(SUM(tk.task_status = 'pending'), 0) AS pending, COALESCE(SUM(tk.task_status = 'in_progress'), 0) AS in_progress,
                COALESCE(SUM(tk.task_status = 'completed'), 0) AS completed, COALESCE(SUM(tk.task_status = 'cancelled'), 0) AS cancelled,
                COALESCE(SUM(" . self::TASK_OVERDUE . "), 0) AS overdue
            FROM ssc_tasks tk LEFT JOIN ssc_task_categories c ON c.category_id = tk.category_id" . $this->whereSql($w) . '
            GROUP BY tk.category_id, c.category_name ORDER BY total DESC, category_name ASC', $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'pending', 'in_progress', 'completed', 'cancelled', 'overdue']), $rows);

        $total = array_sum(array_column($rows, 'total'));
        $done  = array_sum(array_column($rows, 'completed'));
        $cancel = array_sum(array_column($rows, 'cancelled'));
        return ['rows' => $rows, 'summary' => [
            ['label' => 'Total tasks', 'value' => $total], ['label' => 'Pending', 'value' => array_sum(array_column($rows, 'pending'))],
            ['label' => 'In progress', 'value' => array_sum(array_column($rows, 'in_progress'))], ['label' => 'Completed', 'value' => $done],
            ['label' => 'Overdue', 'value' => array_sum(array_column($rows, 'overdue'))],
            ['label' => 'Completion rate', 'value' => ($total - $cancel) > 0 ? round($done / ($total - $cancel) * 100, 1) : 0, 'type' => 'percent'],
        ], 'notes' => ['Completion rate = completed ÷ (all tasks − cancelled). Overdue means a pending or in-progress task past its deadline.']];
    }

    private function rTasksAccomplishment(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = ["tk.task_status = 'completed'"]; $p = [];
        $this->eq($f, 'term', 'tk.term_id', $w, $p);
        $this->eq($f, 'category', 'tk.category_id', $w, $p);
        $this->dateRange($f, 'tk.completed_at', $w, $p);
        $this->search($f, ['tk.task_title'], $w, $p);

        $late = "tk.completed_at > TIMESTAMP(tk.due_date, COALESCE(tk.due_time, '23:59:59'))";
        return $this->listing([
            'select' => "tk.task_id, tk.task_title, c.category_name, t.term_name, tk.due_date, tk.completed_at,
                CASE WHEN tk.completed_at IS NULL THEN NULL WHEN $late THEN 'Late' ELSE 'On time' END AS timeliness,
                (SELECT COUNT(*) FROM ssc_task_assignments a WHERE a.task_id = tk.task_id) AS assignees,
                (SELECT COUNT(*) FROM ssc_task_assignments a2 WHERE a2.task_id = tk.task_id AND a2.assignment_status = 'completed') AS done",
            'from' => $this->taskFrom(), 'where' => $w, 'params' => $p, 'order' => 'tk.completed_at DESC, tk.task_id DESC',
            'summary' => [['Completed tasks', 'COUNT(*)'], ['On time', "COALESCE(SUM(tk.completed_at IS NOT NULL AND NOT ($late)), 0)"], ['Late', "COALESCE(SUM($late), 0)"]],
        ], $page, $pp, $all);
    }

    private function rTasksAssignments(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'officer', 'a.officer_id', $w, $p);
        $this->eq($f, 'term', 'tk.term_id', $w, $p);
        $this->eq($f, 'category', 'tk.category_id', $w, $p);
        $this->eq($f, 'status', 'a.assignment_status', $w, $p);
        $this->dateRange($f, 'a.assigned_at', $w, $p);
        $this->search($f, ['tk.task_title', self::personName('p')], $w, $p);

        return $this->listing([
            'select' => 'a.assignment_id, tk.task_title, ' . self::personName('p') . ' AS person_name, sp.position_name, a.assignment_status, a.assigned_at, a.completed_at, tk.due_date, tk.priority',
            'from' => 'ssc_task_assignments a JOIN ssc_tasks tk ON tk.task_id = a.task_id JOIN ssc_officers o ON o.officer_id = a.officer_id
                LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id' . self::personJoins('p', 'o'),
            'where' => $w, 'params' => $p, 'order' => 'a.assigned_at DESC, a.assignment_id DESC',
            'summary' => [['Assignments', 'COUNT(*)'], ['Pending', "COALESCE(SUM(a.assignment_status = 'pending'), 0)"],
                ['In progress', "COALESCE(SUM(a.assignment_status = 'in_progress'), 0)"], ['Completed', "COALESCE(SUM(a.assignment_status = 'completed'), 0)"]],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * F. Document Management
     * ================================================================ */

    /** Same visibility as DocumentModel. */
    private function docVisible(array $viewer, array &$w, array &$p): void
    {
        if ($viewer['is_super']) {
            return;
        }
        $w[] = "(d.access_level IN ('Public', 'SSC Officers', 'Admin Only') OR d.uploaded_by = " . $this->bind($p, $viewer['user_id']) . ')';
    }

    private function docFilters(array $f, array $viewer, array &$w, array &$p): void
    {
        $this->docVisible($viewer, $w, $p);
        $this->eq($f, 'category', 'd.category_id', $w, $p);
        $this->eq($f, 'status', 'd.status', $w, $p);
        $this->eq($f, 'access_level', 'd.access_level', $w, $p);
        $this->dateRange($f, 'd.created_at', $w, $p);
        $this->termByDate($f, 'd.created_at', $w, $p);
    }

    private const DOC_FROM = 'ssc_documents d LEFT JOIN ssc_document_categories c ON c.category_id = d.category_id';
    private const DOC_VERSIONS = '(SELECT COUNT(*) FROM ssc_document_versions vv WHERE vv.document_id = d.document_id) + 1';

    private function rDocsInventory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->docFilters($f, $v, $w, $p);
        $this->search($f, ['d.title', 'd.description'], $w, $p);

        return $this->listing([
            'select' => 'd.document_id, d.title, c.category_name, d.access_level, d.status, UPPER(d.file_extension) AS file_extension, d.file_size, '
                . self::DOC_VERSIONS . ' AS versions, ' . self::userName('up') . ' AS uploader_name, d.created_at',
            'from' => self::DOC_FROM . self::userJoins('up', 'd.uploaded_by'),
            'where' => $w, 'params' => $p, 'order' => 'd.created_at DESC, d.document_id DESC',
            'summary' => [['Documents', 'COUNT(*)'], ['Active', "COALESCE(SUM(d.status = 'Active'), 0)"], ['Archived', "COALESCE(SUM(d.status = 'Archived'), 0)"],
                ['Storage used', 'COALESCE(SUM(d.file_size), 0)', 'bytes']],
        ], $page, $pp, $all);
    }

    private function rDocsCategory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->docFilters($f, $v, $w, $p);

        $rows = $this->all("SELECT COALESCE(c.category_name, 'Uncategorized') AS category_name, COUNT(*) AS total,
                COALESCE(SUM(d.status = 'Active'), 0) AS active, COALESCE(SUM(d.status = 'Archived'), 0) AS archived, COALESCE(SUM(d.file_size), 0) AS size
            FROM " . self::DOC_FROM . $this->whereSql($w) . ' GROUP BY d.category_id, c.category_name ORDER BY total DESC, category_name ASC', $p);
        $rows = self::share(array_map(fn($r) => self::ints($r, ['total', 'active', 'archived', 'size']), $rows));

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Documents', 'value' => array_sum(array_column($rows, 'total'))],
            ['label' => 'Active', 'value' => array_sum(array_column($rows, 'active'))],
            ['label' => 'Archived', 'value' => array_sum(array_column($rows, 'archived'))],
            ['label' => 'Storage used', 'value' => array_sum(array_column($rows, 'size')), 'type' => 'bytes'],
        ]];
    }

    private function rDocsSubmissions(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->docFilters($f, $v, $w, $p);
        $this->search($f, ['d.title', self::userName('up')], $w, $p);

        return $this->listing([
            'select' => 'd.document_id, d.created_at, d.title, ' . self::userName('up') . ' AS uploader_name, c.category_name, d.access_level, '
                . self::DOC_VERSIONS . ' AS versions, d.status',
            'from' => self::DOC_FROM . self::userJoins('up', 'd.uploaded_by'),
            'where' => $w, 'params' => $p, 'order' => 'd.created_at DESC, d.document_id DESC',
            'summary' => [['Uploads', 'COUNT(*)'], ['People who uploaded', 'COUNT(DISTINCT d.uploaded_by)']],
        ], $page, $pp, $all);
    }

    private function rDocsStatus(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->docFilters($f, $v, $w, $p);

        $rows = $this->all('SELECT d.status, d.access_level, COUNT(*) AS total, COALESCE(SUM(d.file_size), 0) AS size
            FROM ssc_documents d' . $this->whereSql($w) . " GROUP BY d.status, d.access_level
            ORDER BY (d.status = 'Active') DESC, FIELD(d.access_level, 'Public', 'SSC Officers', 'Admin Only', 'Private')", $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'size']), $rows);

        $active = 0; $arch = 0;
        foreach ($rows as $r) {
            $r['status'] === 'Active' ? $active += $r['total'] : $arch += $r['total'];
        }
        return ['rows' => $rows, 'summary' => [
            ['label' => 'Documents', 'value' => $active + $arch], ['label' => 'Active', 'value' => $active], ['label' => 'Archived', 'value' => $arch],
        ]];
    }

    /* ==================================================================
     * G. Permit Requests (drafts are never reported)
     * ================================================================ */

    private function permitFilters(array $f, array &$w, array &$p): void
    {
        $w[] = "p.status <> 'draft'";
        $w[] = 'p.submitted_at IS NOT NULL';
        $this->eq($f, 'status', 'p.status', $w, $p);
        $this->dateRange($f, 'p.submitted_at', $w, $p);
        $this->termByDate($f, 'p.submitted_at', $w, $p);
    }

    private function rPermitsListing(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->permitFilters($f, $w, $p);
        $this->search($f, ['p.permit_reference', 'p.activity_title', 'p.organization_name', self::userName('rq')], $w, $p);

        return $this->listing([
            'select' => 'p.permit_id, p.permit_reference, p.activity_title, p.organization_name, ' . self::userName('rq') . ' AS requester_name,
                p.activity_date, p.expected_participants, p.status, p.submitted_at, p.reviewed_at',
            'from' => 'ssc_permit_requests p' . self::userJoins('rq', 'p.requester_id'),
            'where' => $w, 'params' => $p, 'order' => 'p.submitted_at DESC, p.permit_id DESC',
            'summary' => [['Requests', 'COUNT(*)'], ['Pending', "COALESCE(SUM(p.status = 'pending'), 0)"], ['Under review', "COALESCE(SUM(p.status = 'under_review'), 0)"],
                ['Approved', "COALESCE(SUM(p.status = 'approved'), 0)"], ['Rejected', "COALESCE(SUM(p.status = 'rejected'), 0)"], ['Cancelled', "COALESCE(SUM(p.status = 'cancelled'), 0)"]],
        ], $page, $pp, $all);
    }

    private function rPermitsApproval(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->dateRange($f, 'p.submitted_at', $w, $p);
        $this->termByDate($f, 'p.submitted_at', $w, $p);
        $w[] = 'p.submitted_at IS NOT NULL';
        $w[] = 'a.review_round = (SELECT MAX(r.review_round) FROM ssc_permit_approvals r WHERE r.permit_id = a.permit_id)';

        $rows = $this->all("SELECT CONCAT('Level ', a.approval_level) AS approval_level, COUNT(*) AS total, COALESCE(SUM(a.action = 'pending'), 0) AS pending,
                COALESCE(SUM(a.action = 'approved'), 0) AS approved, COALESCE(SUM(a.action = 'rejected'), 0) AS rejected,
                COALESCE(SUM(a.action = 'returned'), 0) AS returned
            FROM ssc_permit_approvals a JOIN ssc_permit_requests p ON p.permit_id = a.permit_id" . $this->whereSql($w) . '
            GROUP BY a.approval_level ORDER BY a.approval_level ASC', $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'pending', 'approved', 'rejected', 'returned']), $rows);

        $w2 = []; $p2 = [];
        $this->permitFilters($f, $w2, $p2);
        $s = $this->one("SELECT COUNT(*) AS total, COALESCE(SUM(p.status = 'approved'), 0) AS approved, COALESCE(SUM(p.status = 'rejected'), 0) AS rejected,
                COALESCE(SUM(p.status IN ('pending', 'under_review')), 0) AS open FROM ssc_permit_requests p" . $this->whereSql($w2), $p2);
        $decided = (int) $s['approved'] + (int) $s['rejected'];

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Submitted requests', 'value' => (int) $s['total']], ['label' => 'Approved', 'value' => (int) $s['approved']],
            ['label' => 'Rejected', 'value' => (int) $s['rejected']], ['label' => 'Awaiting decision', 'value' => (int) $s['open']],
            ['label' => 'Approval rate', 'value' => $decided > 0 ? round((int) $s['approved'] / $decided * 100, 1) : 0, 'type' => 'percent'],
        ], 'notes' => ['Approval rate = approved ÷ (approved + rejected). The level table counts each request once per level, using its latest review round.']];
    }

    private function rPermitsStatus(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->permitFilters($f, $w, $p);

        $rows = $this->all("SELECT p.status, COUNT(*) AS total,
                ROUND(AVG(CASE WHEN p.status IN ('approved', 'rejected') AND p.reviewed_at IS NOT NULL
                    THEN TIMESTAMPDIFF(HOUR, p.submitted_at, p.reviewed_at) / 24 END), 1) AS avg_days
            FROM ssc_permit_requests p" . $this->whereSql($w) . " GROUP BY p.status
            ORDER BY FIELD(p.status, 'pending', 'under_review', 'approved', 'rejected', 'cancelled')", $p);
        $rows = self::share(array_map(fn($r) => self::ints($r, ['total']) + ['avg_days' => $r['avg_days']], $rows));

        return ['rows' => $rows, 'summary' => [['label' => 'Submitted requests', 'value' => array_sum(array_column($rows, 'total'))]]];
    }

    private function rPermitsHistory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = ['p.submitted_at IS NOT NULL']; $p = [];
        $this->dateRange($f, 'l.created_at', $w, $p);
        $this->termByDate($f, 'p.submitted_at', $w, $p);
        $this->search($f, ['p.permit_reference', 'p.activity_title'], $w, $p);

        return $this->listing([
            'select' => 'l.log_id, l.created_at, p.permit_reference, p.activity_title, l.action_type, l.action_description, ' . self::userName('lu') . ' AS user_name',
            'from' => 'ssc_permit_activity_logs l JOIN ssc_permit_requests p ON p.permit_id = l.permit_id' . self::userJoins('lu', 'l.user_id'),
            'where' => $w, 'params' => $p, 'order' => 'l.created_at DESC, l.log_id DESC',
            'summary' => [['Log entries', 'COUNT(*)'], ['Requests', 'COUNT(DISTINCT p.permit_id)']],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * H. Student Concerns (no descriptions, no messages, confidential tickets masked)
     * ================================================================ */

    private function concernFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'category', 't.category', $w, $p);
        $this->eq($f, 'status', 't.status', $w, $p);
        $this->eq($f, 'priority', 't.priority', $w, $p);
        $this->dateRange($f, 't.submitted_at', $w, $p);
        $this->termByDate($f, 't.submitted_at', $w, $p);
    }

    private function concernSummaryCards(array $f): array
    {
        $w = []; $p = [];
        $this->concernFilters($f, $w, $p);
        $s = $this->one("SELECT COUNT(*) AS total, COALESCE(SUM(t.status IN ('open', 'reopened')), 0) AS open_c,
                COALESCE(SUM(t.status = 'in_progress'), 0) AS prog, COALESCE(SUM(t.status = 'awaiting_response'), 0) AS awaiting,
                COALESCE(SUM(t.status = 'resolved'), 0) AS resolved, COALESCE(SUM(t.status = 'closed'), 0) AS closed,
                COALESCE(SUM(" . self::CONCERN_OVERDUE . "), 0) AS overdue, COALESCE(SUM(t.is_confidential = 1), 0) AS conf,
                ROUND(AVG(CASE WHEN t.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, t.submitted_at, t.resolved_at) / 24 END), 1) AS avg_days
            FROM ssc_concern_tickets t" . $this->whereSql($w), $p);
        return [
            ['label' => 'Total concerns', 'value' => (int) $s['total']], ['label' => 'Open or reopened', 'value' => (int) $s['open_c']],
            ['label' => 'In progress', 'value' => (int) $s['prog']], ['label' => 'Awaiting response', 'value' => (int) $s['awaiting']],
            ['label' => 'Resolved', 'value' => (int) $s['resolved']], ['label' => 'Closed', 'value' => (int) $s['closed']],
            ['label' => 'Overdue', 'value' => (int) $s['overdue']], ['label' => 'Confidential', 'value' => (int) $s['conf']],
            ['label' => 'Avg. days to resolve', 'value' => $s['avg_days'] === null ? 0 : (float) $s['avg_days'], 'type' => 'decimal'],
        ];
    }

    private function rConcernsSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->concernFilters($f, $w, $p);
        $rows = $this->all("SELECT t.priority, COUNT(*) AS total,
                COALESCE(SUM(t.status IN ('open', 'in_progress', 'awaiting_response', 'reopened')), 0) AS active,
                COALESCE(SUM(t.status = 'resolved'), 0) AS resolved, COALESCE(SUM(t.status = 'closed'), 0) AS closed,
                COALESCE(SUM(" . self::CONCERN_OVERDUE . "), 0) AS overdue
            FROM ssc_concern_tickets t" . $this->whereSql($w) . " GROUP BY t.priority ORDER BY FIELD(t.priority, 'urgent', 'high', 'normal', 'low')", $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'active', 'resolved', 'closed', 'overdue']) + ['priority' => $r['priority']], $rows);
        return ['rows' => $rows, 'summary' => $this->concernSummaryCards($f),
            'notes' => ['Overdue means the due date has passed on an open, in-progress or reopened concern.']];
    }

    private function rConcernsCategory(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->concernFilters($f, $w, $p);
        $rows = $this->all("SELECT t.category, COUNT(*) AS total,
                COALESCE(SUM(t.status IN ('open', 'in_progress', 'awaiting_response', 'reopened')), 0) AS active,
                COALESCE(SUM(t.status = 'resolved'), 0) AS resolved, COALESCE(SUM(t.status = 'closed'), 0) AS closed,
                COALESCE(SUM(" . self::CONCERN_OVERDUE . "), 0) AS overdue,
                ROUND(AVG(CASE WHEN t.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, t.submitted_at, t.resolved_at) / 24 END), 1) AS avg_days
            FROM ssc_concern_tickets t" . $this->whereSql($w) . ' GROUP BY t.category ORDER BY total DESC, t.category ASC', $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'active', 'resolved', 'closed', 'overdue']) + ['category' => $r['category'], 'avg_days' => $r['avg_days']], $rows);
        return ['rows' => $rows, 'summary' => [['label' => 'Total concerns', 'value' => array_sum(array_column($rows, 'total'))],
            ['label' => 'Categories in use', 'value' => count($rows)]]];
    }

    private function rConcernsStatus(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->concernFilters($f, $w, $p);
        $rows = $this->all("SELECT t.status, COUNT(*) AS total, COALESCE(SUM(" . self::CONCERN_OVERDUE . "), 0) AS overdue,
                ROUND(AVG(TIMESTAMPDIFF(HOUR, t.submitted_at, COALESCE(t.closed_at, t.resolved_at, NOW())) / 24), 1) AS avg_age
            FROM ssc_concern_tickets t" . $this->whereSql($w) . " GROUP BY t.status
            ORDER BY FIELD(t.status, 'open', 'in_progress', 'awaiting_response', 'reopened', 'resolved', 'closed')", $p);
        $rows = self::share(array_map(fn($r) => self::ints($r, ['total', 'overdue']) + ['status' => $r['status'], 'avg_age' => $r['avg_age']], $rows));
        return ['rows' => $rows, 'summary' => $this->concernSummaryCards($f),
            'notes' => ['Average age counts from submission to resolution or closure, or to now while the concern is still open.']];
    }

    private function rConcernsSubmissions(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->concernFilters($f, $w, $p);

        $mask = fn(string $e) => $v['is_super'] ? $e : "CASE WHEN t.is_confidential = 1 THEN '[Confidential]' ELSE $e END";

        // Search must not reach masked fields, or it would reveal confidential subjects and requesters.
        $q = (string) ($f['search'] ?? '');
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $guard = $v['is_super'] ? '' : 't.is_confidential = 0 AND ';
            $w[] = '(t.ticket_reference LIKE ' . $this->bind($p, $like)
                . " OR ($guard(t.subject LIKE " . $this->bind($p, $like) . ' OR ' . self::userName('rq') . ' LIKE ' . $this->bind($p, $like) . ')))';
        }

        return $this->listing([
            'select' => 't.ticket_id, t.ticket_reference, t.category, ' . $mask('t.subject') . ' AS subject, ' . $mask(self::userName('rq')) . ' AS requester_name,
                t.priority, t.status, t.is_confidential, ' . self::userName('asg') . ' AS assigned_name, t.submitted_at, t.resolved_at, ' . self::CONCERN_OVERDUE . ' AS is_overdue',
            'from' => 'ssc_concern_tickets t' . self::userJoins('rq', 't.requester_id') . self::userJoins('asg', 't.assigned_to'),
            'where' => $w, 'params' => $p, 'order' => 't.submitted_at DESC, t.ticket_id DESC',
            'summary' => [['Concerns', 'COUNT(*)'], ['Open or reopened', "COALESCE(SUM(t.status IN ('open', 'reopened')), 0)"],
                ['In progress', "COALESCE(SUM(t.status = 'in_progress'), 0)"], ['Resolved or closed', "COALESCE(SUM(t.status IN ('resolved', 'closed')), 0)"],
                ['Confidential', 'COALESCE(SUM(t.is_confidential = 1), 0)']],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * I. Duty Monitoring
     * ================================================================ */

    private const DUTY_ASSIGN_FROM = 'ssc_duty_assignments a JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
        JOIN ssc_duty_categories c ON c.category_id = d.category_id LEFT JOIN ssc_duty_attendance att ON att.assignment_id = a.assignment_id
        JOIN ssc_officers o ON o.officer_id = a.officer_id LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id
        LEFT JOIN ssc_terms t ON t.term_id = d.term_id';

    private const ATT = "COALESCE(att.attendance_status, 'not_recorded')";

    private function dutyFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'term', 'd.term_id', $w, $p);
        $this->eq($f, 'category', 'd.category_id', $w, $p);
        $this->eq($f, 'officer', 'a.officer_id', $w, $p);
        $this->dateRange($f, 'd.duty_date', $w, $p);
    }

    private function rDutySummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = ["d.duty_status <> 'cancelled'"]; $p = [];
        $this->dutyFilters($f, $w, $p);

        $att = self::ATT;
        $rows = $this->all("SELECT a.officer_id, " . self::personName('p') . " AS person_name, COUNT(*) AS assigned,
                COALESCE(SUM($att = 'present'), 0) AS present, COALESCE(SUM($att = 'late'), 0) AS late, COALESCE(SUM($att = 'absent'), 0) AS absent,
                COALESCE(SUM($att = 'excused'), 0) AS excused, COALESCE(SUM($att = 'incomplete'), 0) AS incomplete,
                COALESCE(SUM($att = 'not_recorded'), 0) AS not_recorded
            FROM " . self::DUTY_ASSIGN_FROM . self::personJoins('p', 'o') . $this->whereSql($w) . '
            GROUP BY a.officer_id ORDER BY person_name ASC, a.officer_id ASC', $p);

        $tot = ['assigned' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'incomplete' => 0];
        foreach ($rows as &$r) {
            $r = self::ints($r, ['assigned', 'present', 'late', 'absent', 'excused', 'incomplete', 'not_recorded']) + ['person_name' => $r['person_name']];
            $recorded = $r['present'] + $r['late'] + $r['absent'] + $r['incomplete'];
            $r['rate'] = $recorded > 0 ? round(($r['present'] + $r['late']) / $recorded * 100, 1) : null;
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
            }
        }
        unset($r);

        $dw = []; $dp = [];
        $this->eq($f, 'term', 'd.term_id', $dw, $dp);
        $this->eq($f, 'category', 'd.category_id', $dw, $dp);
        $this->dateRange($f, 'd.duty_date', $dw, $dp);
        $ds = $this->one("SELECT COUNT(*) AS total, COALESCE(SUM(d.duty_status = 'completed'), 0) AS completed, COALESCE(SUM(d.duty_status = 'cancelled'), 0) AS cancelled
            FROM ssc_duty_schedules d" . $this->whereSql($dw), $dp);
        $recorded = $tot['present'] + $tot['late'] + $tot['absent'] + $tot['incomplete'];

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Duty schedules', 'value' => (int) $ds['total']], ['label' => 'Completed', 'value' => (int) $ds['completed']],
            ['label' => 'Cancelled', 'value' => (int) $ds['cancelled']], ['label' => 'Officer assignments', 'value' => $tot['assigned']],
            ['label' => 'Attendance rate', 'value' => $recorded > 0 ? round(($tot['present'] + $tot['late']) / $recorded * 100, 1) : 0, 'type' => 'percent'],
        ], 'notes' => ['Attendance rate = (present + late) ÷ (present + late + absent + incomplete). Excused and not-recorded duties, and cancelled duties, are left out of the rate.']];
    }

    private function rDutyAttendance(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->dutyFilters($f, $w, $p);
        if (isset($f['status'])) {
            $w[] = self::ATT . ' = ' . $this->bind($p, $f['status']);
        }
        $this->search($f, ['d.duty_title', self::personName('p')], $w, $p);

        $att = self::ATT;
        return $this->listing([
            'select' => "a.assignment_id, d.duty_date, d.duty_title, c.category_name, " . self::personName('p') . " AS person_name, sp.position_name,
                $att AS attendance, att.time_in, att.time_out",
            'from' => self::DUTY_ASSIGN_FROM . self::personJoins('p', 'o'),
            'where' => $w, 'params' => $p, 'order' => 'd.duty_date DESC, d.start_time DESC, d.duty_id DESC, person_name ASC, a.assignment_id ASC',
            'summary' => [['Records', 'COUNT(*)'], ['Present', "COALESCE(SUM($att = 'present'), 0)"], ['Late', "COALESCE(SUM($att = 'late'), 0)"],
                ['Absent', "COALESCE(SUM($att = 'absent'), 0)"], ['Excused', "COALESCE(SUM($att = 'excused'), 0)"],
                ['Incomplete', "COALESCE(SUM($att = 'incomplete'), 0)"], ['Not recorded', "COALESCE(SUM($att = 'not_recorded'), 0)"]],
        ], $page, $pp, $all);
    }

    private function rDutyAccomplishments(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->dutyFilters($f, $w, $p);
        $this->eq($f, 'status', 'r.report_status', $w, $p);
        $this->search($f, ['d.duty_title', self::personName('p')], $w, $p);

        return $this->listing([
            'select' => 'r.report_id, d.duty_date, d.duty_title, ' . self::personName('p') . ' AS person_name, r.report_status, r.submitted_at, '
                . self::userName('rv') . ' AS reviewer_name, CASE WHEN CHAR_LENGTH(r.accomplishment_description) > 300
                    THEN CONCAT(LEFT(r.accomplishment_description, 300), \'…\') ELSE r.accomplishment_description END AS accomplishment',
            'from' => 'ssc_duty_reports r JOIN ssc_duty_assignments a ON a.assignment_id = r.assignment_id JOIN ssc_duty_schedules d ON d.duty_id = a.duty_id
                JOIN ssc_officers o ON o.officer_id = a.officer_id' . self::personJoins('p', 'o') . self::userJoins('rv', 'r.reviewer_id'),
            'where' => $w, 'params' => $p, 'order' => 'd.duty_date DESC, r.report_id DESC',
            'summary' => [['Reports', 'COUNT(*)'], ['Submitted', "COALESCE(SUM(r.report_status = 'submitted'), 0)"],
                ['Reviewed', "COALESCE(SUM(r.report_status = 'reviewed'), 0)"], ['Revision required', "COALESCE(SUM(r.report_status = 'revision_required'), 0)"]],
        ], $page, $pp, $all);
    }

    private function rDutyRange(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'term', 'd.term_id', $w, $p);
        $this->eq($f, 'category', 'd.category_id', $w, $p);
        $this->eq($f, 'status', 'd.duty_status', $w, $p);
        $this->dateRange($f, 'd.duty_date', $w, $p);
        $this->search($f, ['d.duty_title', 'd.venue'], $w, $p);

        return $this->listing([
            'select' => "d.duty_id, d.duty_date, d.duty_title, c.category_name, t.term_name, d.start_time, d.end_time, d.venue, d.duty_status,
                (SELECT COUNT(*) FROM ssc_duty_assignments a WHERE a.duty_id = d.duty_id) AS assigned,
                (SELECT COUNT(*) FROM ssc_duty_assignments a2 JOIN ssc_duty_attendance at2 ON at2.assignment_id = a2.assignment_id
                  WHERE a2.duty_id = d.duty_id AND at2.attendance_status IN ('present', 'late')) AS attended,
                (SELECT COUNT(*) FROM ssc_duty_assignments a3 JOIN ssc_duty_reports r3 ON r3.assignment_id = a3.assignment_id WHERE a3.duty_id = d.duty_id) AS reports",
            'from' => 'ssc_duty_schedules d JOIN ssc_duty_categories c ON c.category_id = d.category_id LEFT JOIN ssc_terms t ON t.term_id = d.term_id',
            'where' => $w, 'params' => $p, 'order' => 'd.duty_date DESC, d.start_time DESC, d.duty_id DESC',
            'summary' => [['Duty schedules', 'COUNT(*)'], ['Upcoming', "COALESCE(SUM(d.duty_status = 'upcoming'), 0)"], ['Ongoing', "COALESCE(SUM(d.duty_status = 'ongoing'), 0)"],
                ['Completed', "COALESCE(SUM(d.duty_status = 'completed'), 0)"], ['Cancelled', "COALESCE(SUM(d.duty_status = 'cancelled'), 0)"]],
        ], $page, $pp, $all);
    }

    /* ==================================================================
     * J. Elections: counts always; results only once published; voters and votes never joined
     * ================================================================ */

    private function electionFilters(array $f, array &$w, array &$p): void
    {
        $this->eq($f, 'election', 'e.election_id', $w, $p);
        $this->eq($f, 'term', 'e.academic_term_id', $w, $p);
        $this->eq($f, 'status', 'e.status', $w, $p);
        $this->dateRange($f, 'e.start_datetime', $w, $p);
    }

    private const ELECTION_COUNTS = "
        (SELECT COUNT(*) FROM ssc_election_positions x WHERE x.election_id = e.election_id) AS positions,
        (SELECT COUNT(*) FROM ssc_election_candidates x WHERE x.election_id = e.election_id AND x.status = 'approved') AS candidates,
        (SELECT COUNT(*) FROM ssc_election_voters x WHERE x.election_id = e.election_id AND x.eligibility_status = 'eligible') AS eligible,
        (SELECT COUNT(*) FROM ssc_election_voters x WHERE x.election_id = e.election_id AND x.eligibility_status = 'eligible' AND x.has_voted = 1) AS voted";

    private function rElectionsSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->electionFilters($f, $w, $p);
        $this->search($f, ['e.election_title'], $w, $p);

        $r = $this->listing([
            'select' => 'e.election_id, e.election_title, e.election_type, t.term_name, e.status, e.start_datetime, e.end_datetime, ' . self::ELECTION_COUNTS . ',
                e.results_published_at IS NOT NULL AS results_published',
            'from' => 'ssc_elections e LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id',
            'where' => $w, 'params' => $p, 'order' => 'e.start_datetime DESC, e.election_id DESC',
            'summary' => [['Elections', 'COUNT(*)'], ['Upcoming', "COALESCE(SUM(e.status = 'upcoming'), 0)"], ['Ongoing', "COALESCE(SUM(e.status = 'ongoing'), 0)"],
                ['Completed', "COALESCE(SUM(e.status = 'completed'), 0)"], ['Cancelled', "COALESCE(SUM(e.status = 'cancelled'), 0)"]],
        ], $page, $pp, $all);
        foreach ($r['rows'] as &$row) {
            $row['turnout'] = (int) $row['eligible'] > 0 ? round((int) $row['voted'] / (int) $row['eligible'] * 100, 1) : null;
        }
        unset($row);
        return $r;
    }

    private function rElectionsParticipation(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->electionFilters($f, $w, $p);

        $r = $this->listing([
            'select' => "e.election_id, e.election_title, e.status,
                (SELECT COUNT(*) FROM ssc_election_voters x WHERE x.election_id = e.election_id AND x.eligibility_status = 'eligible') AS eligible,
                (SELECT COUNT(*) FROM ssc_election_voters x WHERE x.election_id = e.election_id AND x.eligibility_status <> 'eligible') AS excluded,
                (SELECT COUNT(*) FROM ssc_election_voters x WHERE x.election_id = e.election_id AND x.eligibility_status = 'eligible' AND x.has_voted = 1) AS voted,
                (SELECT COUNT(*) FROM ssc_election_ballots b WHERE b.election_id = e.election_id) AS ballots",
            'from' => 'ssc_elections e', 'where' => $w, 'params' => $p, 'order' => 'e.start_datetime DESC, e.election_id DESC',
        ], $page, $pp, $all);

        $eligible = 0; $voted = 0;
        foreach ($r['rows'] as &$row) {
            $row['not_voted'] = max(0, (int) $row['eligible'] - (int) $row['voted']);
            $row['turnout'] = (int) $row['eligible'] > 0 ? round((int) $row['voted'] / (int) $row['eligible'] * 100, 1) : null;
            $eligible += (int) $row['eligible'];
            $voted += (int) $row['voted'];
        }
        unset($row);
        $r['summary'] = [['label' => 'Elections', 'value' => $r['pagination']['total']], ['label' => 'Eligible voters', 'value' => $eligible],
            ['label' => 'Voted', 'value' => $voted],
            ['label' => 'Turnout', 'value' => $eligible > 0 ? round($voted / $eligible * 100, 1) : 0, 'type' => 'percent']];
        $r['notes'][] = 'Participation shows how many voters took part. It never shows who they voted for.';
        return $r;
    }

    private function electionRow(int $id): array
    {
        $e = $this->one('SELECT e.*, t.term_name FROM ssc_elections e LEFT JOIN ssc_terms t ON t.term_id = e.academic_term_id WHERE e.election_id = :id', [':id' => $id]);
        if (!$e) {
            throw new ReportException('Election not found.', 404);
        }
        return $e;
    }

    private function electionCards(int $id): array
    {
        $r = $this->one("SELECT
                (SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :a AND eligibility_status = 'eligible') AS eligible,
                (SELECT COUNT(*) FROM ssc_election_voters WHERE election_id = :b AND eligibility_status = 'eligible' AND has_voted = 1) AS voted,
                (SELECT COUNT(*) FROM ssc_election_ballots WHERE election_id = :c) AS ballots", [':a' => $id, ':b' => $id, ':c' => $id]);
        $eligible = (int) $r['eligible'];
        return [
            ['label' => 'Eligible voters', 'value' => $eligible], ['label' => 'Voted', 'value' => (int) $r['voted']],
            ['label' => 'Ballots cast', 'value' => (int) $r['ballots']],
            ['label' => 'Turnout', 'value' => $eligible > 0 ? round((int) $r['voted'] / $eligible * 100, 1) : 0, 'type' => 'percent'],
        ];
    }

    private const HELD_BACK = 'Results for this election have not been published yet. Reports show vote totals only after the results are published in Elections.';

    private function rElectionsResults(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $id = (int) $f['election'];
        $e  = $this->electionRow($id);
        $cards = $this->electionCards($id);
        $notes = ['Election: ' . $e['election_title'] . ' (' . ElectionModel::STATUS_LABELS[$e['status']] . ').'];

        if ($e['results_published_at'] === null) {
            return ['rows' => [], 'summary' => $cards, 'notes' => array_merge($notes, [self::HELD_BACK]), 'term_label' => $e['term_name']];
        }

        $ballots = (int) $this->val('SELECT COUNT(*) FROM ssc_election_ballots WHERE election_id = :id', [':id' => $id]);
        $positions = $this->all('SELECT position_id, position_title, max_winners, allow_abstain FROM ssc_election_positions WHERE election_id = :id ORDER BY display_order ASC, position_id ASC', [':id' => $id]);

        $cands = $this->all("SELECT c.position_id, c.candidate_id, " . self::userName('cn') . " AS candidate, COUNT(v.vote_id) AS votes
            FROM ssc_election_candidates c" . self::userJoins('cn', 'c.user_id') . "
            LEFT JOIN ssc_election_votes v ON v.candidate_id = c.candidate_id AND v.position_id = c.position_id AND v.election_id = c.election_id
            WHERE c.election_id = :id AND c.status = 'approved'
            GROUP BY c.candidate_id, c.position_id, candidate ORDER BY votes DESC, candidate ASC", [':id' => $id]);
        $byPos = [];
        foreach ($cands as $c) {
            $byPos[(int) $c['position_id']][] = ['candidate' => $c['candidate'], 'votes' => (int) $c['votes']];
        }
        $voteBallots = [];
        foreach ($this->all('SELECT position_id, COUNT(DISTINCT ballot_id) AS n FROM ssc_election_votes WHERE election_id = :id GROUP BY position_id', [':id' => $id]) as $r) {
            $voteBallots[(int) $r['position_id']] = (int) $r['n'];
        }

        $pct = fn(int $n) => $ballots > 0 ? round($n / $ballots * 100, 1) : null;
        $rows = [];
        foreach ($positions as $pos) {
            $list  = $byPos[(int) $pos['position_id']] ?? [];
            $seats = (int) $pos['max_winners'];
            $boundary = $list[$seats - 1]['votes'] ?? null;
            $next     = $list[$seats]['votes'] ?? null;
            $tied     = $boundary !== null && $next !== null && $boundary === $next;
            foreach ($list as $i => $c) {
                if ($c['votes'] === 0) {
                    $outcome = 'No votes';
                } elseif ($tied && $c['votes'] === $boundary) {
                    $outcome = 'Tie for the last seat';
                } elseif ($i < $seats) {
                    $outcome = 'Elected';
                } else {
                    $outcome = 'Not elected';
                }
                $rows[] = ['position_title' => $pos['position_title'], 'candidate' => $c['candidate'], 'votes' => $c['votes'], 'percent' => $pct($c['votes']), 'outcome' => $outcome];
            }
            if ((int) $pos['allow_abstain'] === 1) {
                $none = max(0, $ballots - ($voteBallots[(int) $pos['position_id']] ?? 0));
                $rows[] = ['position_title' => $pos['position_title'], 'candidate' => '(No vote for this position)', 'votes' => $none, 'percent' => $pct($none), 'outcome' => null];
            }
        }
        $notes[] = 'Share of ballots = votes ÷ all ballots cast in this election. Winners are the top candidates up to the number of seats; equal votes at the last seat are flagged as a tie.';
        return ['rows' => $rows, 'summary' => $cards, 'notes' => $notes, 'term_label' => $e['term_name']];
    }

    private function rElectionsCandidates(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->eq($f, 'election', 'c.election_id', $w, $p);
        $this->eq($f, 'term', 'e.academic_term_id', $w, $p);
        $this->eq($f, 'status', 'c.status', $w, $p);
        $this->search($f, [self::userName('cn'), 'p.position_title', 'e.election_title'], $w, $p);

        return $this->listing([
            'select' => 'c.candidate_id, e.election_title, p.position_title, ' . self::userName('cn') . ' AS candidate, c.status, c.created_at, c.reviewed_at',
            'from' => 'ssc_election_candidates c JOIN ssc_elections e ON e.election_id = c.election_id JOIN ssc_election_positions p ON p.position_id = c.position_id'
                . self::userJoins('cn', 'c.user_id'),
            'where' => $w, 'params' => $p, 'order' => 'e.start_datetime DESC, e.election_id DESC, p.display_order ASC, candidate ASC, c.candidate_id ASC',
            'summary' => [['Applications', 'COUNT(*)'], ['Approved', "COALESCE(SUM(c.status = 'approved'), 0)"], ['Pending', "COALESCE(SUM(c.status = 'pending'), 0)"],
                ['Rejected', "COALESCE(SUM(c.status = 'rejected'), 0)"], ['Withdrawn', "COALESCE(SUM(c.status = 'withdrawn'), 0)"]],
        ], $page, $pp, $all);
    }

    private function rElectionsStatistics(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $id = (int) $f['election'];
        $e  = $this->electionRow($id);
        $published = $e['results_published_at'] !== null;
        $cards = $this->electionCards($id);
        $ballots = (int) $this->val('SELECT COUNT(*) FROM ssc_election_ballots WHERE election_id = :id', [':id' => $id]);

        $rows = $this->all("SELECT p.position_id, p.position_title, p.max_winners,
                (SELECT COUNT(*) FROM ssc_election_candidates c WHERE c.position_id = p.position_id) AS applications,
                (SELECT COUNT(*) FROM ssc_election_candidates c WHERE c.position_id = p.position_id AND c.status = 'approved') AS approved
            FROM ssc_election_positions p WHERE p.election_id = :id ORDER BY p.display_order ASC, p.position_id ASC", [':id' => $id]);

        $votes = []; $voteBallots = [];
        if ($published) {
            foreach ($this->all('SELECT position_id, COUNT(*) AS n, COUNT(DISTINCT ballot_id) AS b FROM ssc_election_votes WHERE election_id = :id GROUP BY position_id', [':id' => $id]) as $r) {
                $votes[(int) $r['position_id']] = (int) $r['n'];
                $voteBallots[(int) $r['position_id']] = (int) $r['b'];
            }
        }
        foreach ($rows as &$row) {
            $row = self::ints($row, ['max_winners', 'applications', 'approved']) + ['position_title' => $row['position_title']];
            $pid = (int) $row['position_id'];
            $row['votes_cast'] = $published ? ($votes[$pid] ?? 0) : null;
            $row['abstained']  = $published ? max(0, $ballots - ($voteBallots[$pid] ?? 0)) : null;
        }
        unset($row);

        $notes = ['Election: ' . $e['election_title'] . ' (' . ElectionModel::STATUS_LABELS[$e['status']] . ').'];
        if (!$published) {
            $notes[] = self::HELD_BACK . ' Vote and abstention columns are blank until then.';
        }
        return ['rows' => $rows, 'summary' => $cards, 'notes' => $notes, 'term_label' => $e['term_name']];
    }

    /* ==================================================================
     * K. Surveys: aggregated only, never respondent identities or text answers
     * ================================================================ */

    private function surveyVisible(array $viewer, array &$w, array &$p): void
    {
        if ($viewer['is_super']) {
            return;
        }
        $w[] = "(s.status <> 'draft' OR s.created_by = " . $this->bind($p, $viewer['user_id']) . ')';
    }

    private function surveyFilters(array $f, array $viewer, array &$w, array &$p): void
    {
        $this->surveyVisible($viewer, $w, $p);
        $this->eq($f, 'category', 's.survey_category', $w, $p);
        $this->eq($f, 'status', 's.status', $w, $p);
        $this->dateRange($f, 's.created_at', $w, $p);
        $this->termByDate($f, 's.created_at', $w, $p);
    }

    private function rSurveysSummary(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->surveyFilters($f, $v, $w, $p);

        $rows = $this->all("SELECT s.survey_category AS category, COUNT(*) AS total, COALESCE(SUM(s.status = 'draft'), 0) AS draft,
                COALESCE(SUM(s.status = 'published'), 0) AS published, COALESCE(SUM(s.status = 'closed'), 0) AS closed,
                COALESCE(SUM(s.status = 'archived'), 0) AS archived,
                COALESCE(SUM((SELECT COUNT(*) FROM ssc_survey_responses r WHERE r.survey_id = s.survey_id)), 0) AS responses
            FROM ssc_surveys s" . $this->whereSql($w) . ' GROUP BY s.survey_category ORDER BY total DESC, category ASC', $p);
        $rows = array_map(fn($r) => self::ints($r, ['total', 'draft', 'published', 'closed', 'archived', 'responses']) + ['category' => $r['category']], $rows);

        return ['rows' => $rows, 'summary' => [
            ['label' => 'Surveys', 'value' => array_sum(array_column($rows, 'total'))], ['label' => 'Published', 'value' => array_sum(array_column($rows, 'published'))],
            ['label' => 'Closed', 'value' => array_sum(array_column($rows, 'closed'))], ['label' => 'Archived', 'value' => array_sum(array_column($rows, 'archived'))],
            ['label' => 'Draft', 'value' => array_sum(array_column($rows, 'draft'))], ['label' => 'Responses', 'value' => array_sum(array_column($rows, 'responses'))],
        ], 'notes' => ['Drafts written by other admins are not included.']];
    }

    private function rSurveysParticipation(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->surveyFilters($f, $v, $w, $p);
        $this->search($f, ['s.survey_title'], $w, $p);

        $r = $this->listing([
            'select' => 's.survey_id, s.survey_title, s.survey_category, s.status, s.is_anonymous, s.allow_multiple_responses,
                (SELECT COUNT(*) FROM ssc_survey_questions q WHERE q.survey_id = s.survey_id) AS questions,
                (SELECT COUNT(*) FROM ssc_survey_responses rr WHERE rr.survey_id = s.survey_id) AS responses',
            'from' => 'ssc_surveys s', 'where' => $w, 'params' => $p, 'order' => 's.created_at DESC, s.survey_id DESC',
            'summary' => [['Surveys', 'COUNT(*)'], ['Responses', 'COALESCE(SUM((SELECT COUNT(*) FROM ssc_survey_responses r WHERE r.survey_id = s.survey_id)), 0)']],
        ], $page, $pp, $all);

        $eligible = (new SurveyModel($this->db))->eligibleRespondentCount();
        foreach ($r['rows'] as &$row) {
            $row['eligible'] = $eligible;
            $row['rate'] = ((int) $row['allow_multiple_responses'] === 0 && $eligible > 0)
                ? round(min(100, (int) $row['responses'] / $eligible * 100), 1) : null;
        }
        unset($row);
        $r['notes'][] = 'Eligible respondents are active superadmin and admin accounts. The rate is shown only for surveys that allow one response per person; otherwise it cannot be measured.';
        return $r;
    }

    private function rSurveysResponses(array $f, array $v, int $page, int $pp, bool $all): array
    {
        $w = []; $p = [];
        $this->surveyFilters($f, $v, $w, $p);
        $this->search($f, ['s.survey_title'], $w, $p);

        $r = $this->listing([
            'select' => 's.survey_id, s.survey_title, s.status, s.is_anonymous, s.created_by,
                (SELECT COUNT(*) FROM ssc_survey_responses rr WHERE rr.survey_id = s.survey_id) AS responses,
                (SELECT MIN(DATE(rr.submitted_at)) FROM ssc_survey_responses rr WHERE rr.survey_id = s.survey_id) AS first_response,
                (SELECT MAX(DATE(rr.submitted_at)) FROM ssc_survey_responses rr WHERE rr.survey_id = s.survey_id) AS last_response',
            'from' => 'ssc_surveys s', 'where' => $w, 'params' => $p, 'order' => 's.created_at DESC, s.survey_id DESC',
            'summary' => [['Surveys', 'COUNT(*)'], ['Responses', 'COALESCE(SUM((SELECT COUNT(*) FROM ssc_survey_responses r WHERE r.survey_id = s.survey_id)), 0)']],
        ], $page, $pp, $all);

        foreach ($r['rows'] as &$row) {
            $mayShow = $v['is_super'] || (int) $row['created_by'] === $v['user_id'];
            $enough  = (int) $row['is_anonymous'] === 0 || (int) $row['responses'] >= SurveyModel::MIN_ANON_GROUP;
            if (!$mayShow || !$enough) {
                $row['first_response'] = null;
                $row['last_response']  = null;
            }
            unset($row['created_by']);
        }
        unset($row);
        $r['notes'][] = 'Response dates appear only for the survey’s creator or a superadmin, and are hidden for anonymous surveys with fewer than ' . SurveyModel::MIN_ANON_GROUP . ' responses.';
        return $r;
    }

    /** Loads a survey through SurveyModel (so its visibility and anonymity rules apply) and checks results access. */
    private function surveyForResults(array $f, array $v): array
    {
        $sm = new SurveyModel($this->db);
        $s  = $sm->getSurvey((int) $f['survey'], ['user_id' => $v['user_id'], 'is_super' => $v['is_super'], 'is_admin' => $v['is_admin']]);
        if (!$s) {
            throw new ReportException('Survey not found.', 404);
        }
        if (!$v['is_super'] && (int) $s['created_by'] !== $v['user_id']) {
            throw new ReportException('Only the survey’s creator or a superadmin can view its results.', 403);
        }
        return [$sm, $s, $sm->getResults($s)];
    }

    private function surveyCards(array $s, array $res): array
    {
        return [
            ['label' => 'Responses', 'value' => (int) $res['total_responses']],
            ['label' => 'Participation rate', 'value' => $res['participation_rate'], 'type' => 'percent'],
            ['label' => 'Questions', 'value' => count($res['questions'])],
            ['label' => 'Anonymous', 'value' => $s['is_anonymous'] ? 1 : 0, 'type' => 'yesno'],
        ];
    }

    private function rSurveysResults(array $f, array $v, int $page, int $pp, bool $all): array
    {
        [, $s, $res] = $this->surveyForResults($f, $v);
        $rows = [];
        foreach ($res['questions'] as $i => $q) {
            $base = ['n' => $i + 1, 'question' => $q['question_text'], 'type' => SurveyModel::QUESTION_TYPES[$q['question_type']] ?? $q['question_type']];
            if ($q['suppressed']) {
                $rows[] = $base + ['answer' => 'Hidden until at least ' . $res['min_group'] . ' people have answered', 'responses' => null, 'percent' => null];
            } elseif ($q['is_text']) {
                $rows[] = $base + ['answer' => 'Written answers are not included in reports', 'responses' => $q['answered'], 'percent' => null];
            } else {
                foreach ($q['distribution'] as $d) {
                    $rows[] = $base + ['answer' => $d['label'], 'responses' => $d['count'], 'percent' => $d['percent']];
                }
                if ($q['question_type'] === 'rating') {
                    $rows[] = $base + ['answer' => 'Average rating: ' . ($q['average'] ?? '—'), 'responses' => null, 'percent' => null];
                }
            }
        }
        $notes = ['Survey: ' . $s['survey_title'] . ($s['is_anonymous'] ? ' (anonymous).' : '.')];
        if ($res['suppressed']) {
            $notes[] = 'This anonymous survey has fewer than ' . $res['min_group'] . ' responses, so results are hidden to protect respondents.';
        }
        return ['rows' => $rows, 'summary' => $this->surveyCards($s, $res), 'notes' => $notes];
    }

    private function rSurveysQuestions(array $f, array $v, int $page, int $pp, bool $all): array
    {
        [, $s, $res] = $this->surveyForResults($f, $v);
        $total = (int) $res['total_responses'];
        $rows = [];
        foreach ($res['questions'] as $i => $q) {
            $row = ['n' => $i + 1, 'question' => $q['question_text'], 'type' => SurveyModel::QUESTION_TYPES[$q['question_type']] ?? $q['question_type'],
                'is_required' => $q['is_required'] ? 1 : 0, 'answered' => null, 'rate' => null, 'top' => null, 'average' => null];
            if ($q['suppressed']) {
                $row['top'] = 'Hidden (too few answers)';
            } else {
                $row['answered'] = $q['answered'];
                $row['rate'] = $total > 0 ? round($q['answered'] / $total * 100, 1) : null;
                if ($q['is_text']) {
                    $row['top'] = 'Written answers (not shown)';
                } elseif (!empty($q['distribution'])) {
                    $best = null;
                    foreach ($q['distribution'] as $d) {
                        if ($best === null || $d['count'] > $best['count']) {
                            $best = $d;
                        }
                    }
                    $row['top'] = $best && $best['count'] > 0 ? $best['label'] . ' (' . $best['percent'] . '%)' : null;
                    $row['average'] = $q['question_type'] === 'rating' ? ($q['average'] ?? null) : null;
                }
            }
            $rows[] = $row;
        }
        $notes = ['Survey: ' . $s['survey_title'] . ($s['is_anonymous'] ? ' (anonymous).' : '.')];
        if ($res['suppressed']) {
            $notes[] = 'This anonymous survey has fewer than ' . $res['min_group'] . ' responses, so question details are hidden.';
        }
        return ['rows' => $rows, 'summary' => $this->surveyCards($s, $res), 'notes' => $notes];
    }

    /* ==================================================================
     * Dashboard and filter options
     * ================================================================ */

    /** Real counts only. A metric whose table is missing is left out, never faked. */
    public function dashboard(array $viewer): array
    {
        $dw = []; $dp = [];
        $this->docVisible($viewer, $dw, $dp);
        $sw = []; $sp = [];
        $this->surveyVisible($viewer, $sw, $sp);

        $metrics = [
            ['organizations', 'Organizations', 'fa-sitemap', "SELECT COUNT(*) AS n, COALESCE(SUM(organization_status = 'active'), 0) AS a FROM ssc_organizations o", [], 'active'],
            ['officers', 'Officers', 'fa-user-tie', "SELECT COUNT(*) AS n, COALESCE(SUM(officer_status = 'active'), 0) AS a FROM ssc_officers o", [], 'active'],
            ['events', 'Events', 'fa-calendar-days', 'SELECT COUNT(*) AS n, COALESCE(SUM((' . self::EVENT_STATUS . ") = 'upcoming'), 0) AS a FROM ssc_events e", [], 'upcoming'],
            ['tasks', 'Tasks', 'fa-list-check', 'SELECT COUNT(*) AS n, COALESCE(SUM(' . self::TASK_OVERDUE . '), 0) AS a FROM ssc_tasks tk', [], 'overdue'],
            ['documents', 'Documents', 'fa-folder-open', "SELECT COUNT(*) AS n, COALESCE(SUM(d.status = 'Archived'), 0) AS a FROM ssc_documents d" . $this->whereSql($dw), $dp, 'archived'],
            ['permits', 'Permit requests', 'fa-file-signature', "SELECT COUNT(*) AS n, COALESCE(SUM(p.status IN ('pending', 'under_review')), 0) AS a FROM ssc_permit_requests p WHERE p.status <> 'draft' AND p.submitted_at IS NOT NULL", [], 'awaiting decision'],
            ['concerns', 'Student concerns', 'fa-comments', "SELECT COUNT(*) AS n, COALESCE(SUM(t.status IN ('open', 'in_progress', 'awaiting_response', 'reopened')), 0) AS a FROM ssc_concern_tickets t", [], 'still open'],
            ['duty', 'Duty records', 'fa-user-clock', "SELECT COUNT(*) AS n, COALESCE(SUM(d.duty_status = 'completed'), 0) AS a FROM ssc_duty_schedules d", [], 'completed'],
            ['elections', 'Elections', 'fa-check-to-slot', "SELECT COUNT(*) AS n, COALESCE(SUM(e.status = 'completed'), 0) AS a FROM ssc_elections e", [], 'completed'],
            ['surveys', 'Surveys', 'fa-square-poll-vertical', "SELECT COUNT(*) AS n, COALESCE(SUM(s.status = 'published'), 0) AS a FROM ssc_surveys s" . $this->whereSql($sw), $sp, 'published'],
        ];

        $out = [];
        foreach ($metrics as [$key, $label, $icon, $sql, $params, $sub]) {
            try {
                $r = $this->one($sql, $params);
                $out[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'value' => (int) $r['n'], 'sub' => number_format((int) $r['a']) . ' ' . $sub];
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
                    throw $e;
                }
            }
        }
        return $out;
    }

    /** Dropdown contents for the filter bar. Surveys follow the viewer's visibility. */
    public function options(array $viewer): array
    {
        $pick = function (string $sql, array $params = []): array {
            try {
                return $this->all($sql, $params);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
                    throw $e;
                }
                return [];
            }
        };
        $cat = fn(string $table) => $pick("SELECT category_id AS id, category_name AS name FROM $table ORDER BY category_name ASC");

        $sw = []; $sp = [];
        $this->surveyVisible($viewer, $sw, $sp);

        return [
            'current_term_id' => $this->currentTermId(),
            'terms'         => $pick('SELECT term_id AS id, term_name AS name FROM ssc_terms ORDER BY start_date DESC, term_id DESC'),
            'positions'     => $pick('SELECT position_id AS id, position_name AS name FROM ssc_positions ORDER BY position_name ASC'),
            'roles'         => $pick('SELECT role_id AS id, role_name AS name FROM ssc_roles ORDER BY role_name ASC'),
            'organizations' => $pick('SELECT organization_id AS id, organization_name AS name FROM ssc_organizations ORDER BY organization_name ASC'),
            'officers'      => $pick('SELECT o.officer_id AS id, CONCAT(' . self::personName('p') . ", ' – ', COALESCE(sp.position_name, 'No position'), ' (', COALESCE(t.term_name, 'no term'), ')') AS name
                FROM ssc_officers o LEFT JOIN ssc_positions sp ON sp.position_id = o.position_id LEFT JOIN ssc_terms t ON t.term_id = o.term_id" . self::personJoins('p', 'o') . '
                ORDER BY t.start_date DESC, name ASC LIMIT 1000'),
            'events'        => $pick('SELECT event_id AS id, event_title AS name FROM ssc_events ORDER BY start_date DESC, event_id DESC LIMIT 500'),
            'elections'     => $pick('SELECT election_id AS id, election_title AS name FROM ssc_elections ORDER BY start_datetime DESC, election_id DESC'),
            'surveys'       => $pick('SELECT s.survey_id AS id, s.survey_title AS name FROM ssc_surveys s' . $this->whereSql($sw) . ' ORDER BY s.created_at DESC, s.survey_id DESC LIMIT 500', $sp),
            'event_cat'     => $cat('ssc_event_categories'),
            'task_cat'      => $cat('ssc_task_categories'),
            'document_cat'  => $cat('ssc_document_categories'),
            'duty_cat'      => $cat('ssc_duty_categories'),
        ];
    }
}