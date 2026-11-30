<?php

namespace Ibinet\Helpers;

use Ibinet\Models\RolePermission;
use Ibinet\Models\User;
use Ibinet\Models\UserProject;

class UserHelper
{
    /**
     * "All data" in IDC > Role, one per app. A holder's lists, detail pages
     * and dashboard in that app skip the project, region, home base and
     * "only my rows" filters, so an administrator sees every row without
     * sitting on every project team.
     *
     * It widens which rows are shown. What a holder may do on a row still
     * needs that action's own permission (IBOS Finish works on any report the
     * list shows), and approvals still go to whoever the flow names.
     */
    public const VIEW_ALL_PERMISSIONS = [
        'IBOS' => 'ibos.data.view_all',
        'IFAS' => 'ifas.data.view_all',
    ];

    /**
     * Whether this user's role holds the app's "All data" permission.
     *
     * @param User|string|null $user  a user or a user id
     * @param string $app  'IBOS' or 'IFAS'
     */
    public static function seesAllData($user, string $app): bool
    {
        $permission = self::VIEW_ALL_PERMISSIONS[$app] ?? null;
        $userId = $user instanceof User ? $user->getKey() : $user;

        if (!$permission || !$userId) {
            return false;
        }

        return RolePermission::where('permission_id', $permission)
            ->whereIn('role_id', User::query()->select('role_id')->whereKey($userId))
            ->exists();
    }

    /**
     * The projects an app's lists and dashboard show this user. Same shape as
     * getUserProjectByRoles(), plus 'all': true for a holder of the app's
     * "All data", whose 'projects' is then empty. As on every listing, an
     * empty 'projects' means no project filter.
     *
     * Only for what is shown. Checks on what a user may change keep using
     * getUserProjectByRoles(), so "All data" never widens them.
     *
     * @param User|string $user  a user or a user id
     * @param string $app  'IBOS' or 'IFAS'
     * @return array{projects: array<int, string>, all: bool}
     */
    public static function projectsToView($user, string $app): array
    {
        if (self::seesAllData($user, $app)) {
            return ['projects' => [], 'all' => true];
        }

        $userId = $user instanceof User ? $user->getKey() : $user;

        return self::getUserProjectByRoles($userId, [$app]) + ['all' => false];
    }

    public static function getUserRegionArray($auth)
    {
        if (!$auth) {
            return [];
        }

        $regions = [];
        foreach ($auth->region ?? [] as $region) {
            $regions[] = $region->id;
        }

        return $regions;
    }

    public static function getUserHomebaseArray($auth)
    {
        if (!$auth) {
            return [];
        }

        $homebases = [];
        foreach ($auth->homebase ?? [] as $homebase) {
            $homebases[] = $homebase->id;
        }

        return $homebases;
    }

    public static function getUserProjectArray($auth)
    {
        if (!$auth) {
            return [];
        }

        $projects = [];
        foreach ($auth->project ?? [] as $project) {
            $projects[] = $project->id;
        }

        return $projects;
    }

    /**
     * Get user projects by roles efficiently
     *
     * @param string $userId
     * @param array|string $modules
     * @return array
     */
    public static function getUserProjectByRoles($userId, $modules)
    {
        $modules = is_array($modules) ? $modules : [$modules];

        if (in_array('IFAS', $modules)) {
            $rows = UserProject::where('user_id', $userId)
                ->where('type', UserProject::TYPE_FINANCE)
                ->get();

            $userProjects = $rows->map(function ($row) {
                return $row->project_id;
            })->filter()->unique()->values()->toArray();
        } elseif (in_array('IBOS', $modules)) {
            $rows = UserProject::where('user_id', $userId)
                ->where('type', UserProject::TYPE_PROJECT_MANAGER)
                ->get();

            $userProjects = $rows->map(function ($row) {
                return $row->project_id;
            })->filter()->unique()->values()->toArray();
        } else {
            $userProjects = [];
        }

        return ['projects' => $userProjects];
    }
}
