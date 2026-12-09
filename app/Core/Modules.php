<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Navigation and module registry (spec section 28).
 * "phase" is the implementation phase; a module whose phase is later than
 * CURRENT_PHASE renders an honest "not built yet" page rather than fake UI.
 */
final class Modules
{
    public const CURRENT_PHASE = 1;

    public const ALL = [
        'dashboard'          => ['label' => 'Dashboard',          'group' => 'Workspace',  'path' => '/',                  'icon' => 'grid',     'phase' => 1],
        'sheikha'            => ['label' => 'Sheikha AI',         'group' => 'Workspace',  'path' => '/sheikha',           'icon' => 'spark',    'phase' => 6],
        'projects'           => ['label' => 'Projects',           'group' => 'Workspace',  'path' => '/projects',          'icon' => 'folder',   'phase' => 6],
        'skills'             => ['label' => 'Skills',             'group' => 'Workspace',  'path' => '/skills',            'icon' => 'bolt',     'phase' => 6],
        'work_emails'        => ['label' => 'Work Emails',        'group' => 'Email',      'path' => '/emails',            'icon' => 'mail',     'phase' => 2],
        'review_replies'     => ['label' => 'Review Replies',     'group' => 'Email',      'path' => '/replies',           'icon' => 'reply',    'phase' => 3],
        'unattended'         => ['label' => 'Unattended Emails',  'group' => 'Email',      'path' => '/unattended',        'icon' => 'alert',    'phase' => 3],
        'calendar'           => ['label' => 'Calendar',           'group' => 'Schedule',   'path' => '/calendar',          'icon' => 'calendar', 'phase' => 4],
        'tasks'              => ['label' => 'Tasks',              'group' => 'Schedule',   'path' => '/tasks',             'icon' => 'check',    'phase' => 4],
        'meetings'           => ['label' => 'Meetings',           'group' => 'Schedule',   'path' => '/meetings',          'icon' => 'mic',      'phase' => 5],
        'meeting_history'    => ['label' => 'Meeting History',    'group' => 'Schedule',   'path' => '/meetings/history',  'icon' => 'history',  'phase' => 5],
        'clients'            => ['label' => 'Clients',            'group' => 'Knowledge',  'path' => '/clients',           'icon' => 'users',    'phase' => 7],
        'company_profile'    => ['label' => 'Company Profile',    'group' => 'Knowledge',  'path' => '/company',           'icon' => 'building', 'phase' => 7],
        'renewals'           => ['label' => 'Renewals',           'group' => 'Knowledge',  'path' => '/renewals',          'icon' => 'refresh',  'phase' => 8],
        'document_studio'    => ['label' => 'Document Studio',    'group' => 'Create',     'path' => '/documents',         'icon' => 'doc',      'phase' => 8],
        'image_generation'   => ['label' => 'Image Generation',   'group' => 'Create',     'path' => '/images',            'icon' => 'image',    'phase' => 6],
        'reports'            => ['label' => 'Reports',            'group' => 'Operations', 'path' => '/reports',           'icon' => 'chart',    'phase' => 3],
        'notifications'      => ['label' => 'Notifications',      'group' => 'Operations', 'path' => '/notifications',     'icon' => 'bell',     'phase' => 1],
        'workflow_history'   => ['label' => 'Workflow History',   'group' => 'Operations', 'path' => '/workflows',         'icon' => 'flow',     'phase' => 3],
        'settings'           => ['label' => 'Settings',           'group' => 'Admin',      'path' => '/settings',          'icon' => 'cog',      'phase' => 1],
        'user_management'    => ['label' => 'User Management',    'group' => 'Admin',      'path' => '/users',             'icon' => 'shield',   'phase' => 1],
    ];

    public static function built(string $key): bool
    {
        return (self::ALL[$key]['phase'] ?? 99) <= self::CURRENT_PHASE;
    }

    /** Navigation grouped, filtered by the current user's permissions. */
    public static function nav(): array
    {
        $groups = [];
        foreach (self::ALL as $key => $m) {
            if (Auth::can($key)) {
                $groups[$m['group']][$key] = $m;
            }
        }
        return $groups;
    }
}
