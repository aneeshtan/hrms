<?php

/*
 * Permissions by role. "*" grants every permission; a "!permission" entry beside it takes that one back out. The People
 * area itself needs no permission: everyone on staff reaches their own leave, documents and requests there, and a
 * reporting manager acts for their direct reports through the reporting lines.
 *
 * manage_hr keeps the employee files and staff documents, sets the leave allowances and decides anyone's leave (and
 * follows the HR scopes: a grant over a country or company narrows it). manage_team adds and edits staff accounts and
 * changes their roles.
 *
 * Quality control follows the administrator's access, less changing staff accounts and roles. Its row stays editable,
 * unlike the administrator's.
 */
return [

    'roles' => [
        'administrator' => ['*'],
        'quality_control' => ['*', '!manage_team', '!manage_roles'],
        'human_resources' => ['manage_hr'],
        'manager' => [],
        'employee' => [],
        'machine_service' => [],
    ],

    /*
     * Permissions no role holds by default (administrators hold every permission). They exist so they can be switched
     * on per role.
     */
    'unassigned' => ['manage_team', 'manage_roles'],

    // Permission required by action name, for API-style endpoints that check an action rather than a permission.
    'actions' => [],
];
