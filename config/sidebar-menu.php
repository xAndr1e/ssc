<?php
/**
 * config/sidebar-menu.php
 * ---------------------------------------------------------------
 * Single source of truth for:
 *   1. which links appear in the sidebar
 *   2. which roles may open each page (used by the sidebar AND the page guard)
 *
 * To change who sees what, edit the 'roles' arrays below. Nothing else.
 * Roles: superadmin | admin | staff
 */

if (!function_exists('ssc_normalize_role')) {

    /** "Super Admin", "super_admin", "SUPERADMIN" -> "superadmin" */
    function ssc_normalize_role($role): string
    {
        $role = strtolower(trim((string) $role));
        return preg_replace('/[\s_\-]+/', '', $role);
    }

    function ssc_role_label(string $role): string
    {
        $labels = [
            'superadmin' => 'Super Admin',
            'admin'      => 'Admin',
            'staff'      => 'Staff',
        ];
        return $labels[$role] ?? 'Unknown';
    }

    /** Full menu definition. 'page' = file name inside /views */
    function ssc_sidebar_menu(): array
    {
        $all   = ['superadmin', 'admin', 'staff'];
        $admin = ['superadmin', 'admin'];
        $sa    = ['superadmin'];

        return [
            [
                'label' => 'Main',
                'items' => [
                    ['page' => 'dashboard.php',             'label' => 'Dashboard',            'icon' => 'fa-gauge-high',        'roles' => $all],
                    ['page' => 'announcement-and-news.php', 'label' => 'Announcements & News', 'icon' => 'fa-bullhorn',          'roles' => $all],
                    ['page' => 'notifications.php',         'label' => 'Notifications',        'icon' => 'fa-bell',              'roles' => $all],
                ],
            ],
            [
                'label' => 'Council Operations',
                'items' => [
                    ['page' => 'officers.php',              'label' => 'Officers',             'icon' => 'fa-user-tie',          'roles' => $admin],
                    ['page' => 'organization.php','label' => 'Organizations',       'icon' => 'fa-sitemap',           'roles' => $admin],
                    ['page' => 'elections.php',             'label' => 'Elections',            'icon' => 'fa-check-to-slot',     'roles' => $admin],
                    ['page' => 'events-and-activities.php', 'label' => 'Events & Activities',  'icon' => 'fa-calendar-days',     'roles' => $all],
                    ['page' => 'task-management.php',       'label' => 'Task Management',      'icon' => 'fa-list-check',        'roles' => $all],
                    ['page' => 'duty-monitoring.php',       'label' => 'Duty Monitoring',      'icon' => 'fa-user-clock',        'roles' => $all],
                    ['page' => 'document-management.php',   'label' => 'Documents',            'icon' => 'fa-folder-open',       'roles' => $all],
                ],
            ],
            [
                'label' => 'Student Services',
                'items' => [
                    ['page' => 'student-concern.php',       'label' => 'Student Concerns',     'icon' => 'fa-comments',          'roles' => $all],
                    ['page' => 'permit-request.php',        'label' => 'Permit Requests',      'icon' => 'fa-file-signature',    'roles' => $all],
                    ['page' => 'survey.php',                'label' => 'Surveys',              'icon' => 'fa-square-poll-vertical', 'roles' => $admin],
                ],
            ],
            [
                'label' => 'Insights',
                'items' => [
                    ['page' => 'reports.php',               'label' => 'Reports',              'icon' => 'fa-chart-line',        'roles' => $admin],
                ],
            ],
            [
                'label' => 'System',
                'items' => [
                    ['page' => 'users-management.php',      'label' => 'User Management',      'icon' => 'fa-users-gear',        'roles' => $sa],
                    ['page' => 'activity-logs.php',         'label' => 'Activity Logs',        'icon' => 'fa-clock-rotate-left', 'roles' => $sa],
                    ['page' => 'system-setting.php',        'label' => 'System Settings',      'icon' => 'fa-gear',              'roles' => $sa],
                ],
            ],
        ];
    }

    /** Menu filtered for one role. Sections with no visible items are dropped. */
    function ssc_sidebar_for_role(string $role): array
    {
        $out = [];
        foreach (ssc_sidebar_menu() as $section) {
            $items = array_values(array_filter(
                $section['items'],
                fn ($item) => in_array($role, $item['roles'], true)
            ));
            if ($items) {
                $out[] = ['label' => $section['label'], 'items' => $items];
            }
        }
        return $out;
    }

    function ssc_can_access(string $page, string $role): bool
    {
        foreach (ssc_sidebar_menu() as $section) {
            foreach ($section['items'] as $item) {
                if ($item['page'] === $page) {
                    return in_array($role, $item['roles'], true);
                }
            }
        }
        return true; // page not in the menu (e.g. profile) -> not restricted here
    }
}