<?php

namespace App\Support;

class MuseModuleAccess
{
    /**
     * Module access by jobdesk. Values are the owners allowed to read and
     * write. Han, Yurneth, and Edith are added to every module by allows().
     */
    private const MODULES = [
        'test' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => []],
        'subtasks' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith']],
        'attachments' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith']],
        'habits' => ['read' => ['yurneth'], 'write' => ['yurneth']],
        'journals' => ['read' => ['yurneth', 'edith', 'rinne'], 'write' => ['yurneth', 'edith']],
        'books' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'edith']],
        'book-notes' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'edith']],
        'book-bookmarks' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'edith']],
        'stories' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa'], 'write' => ['yurneth', 'yutia', 'ernan']],
        'memories' => ['read' => ['yurneth', 'edith', 'rinne'], 'write' => []],
        'mind-maps' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne']],
        'mind-map-nodes' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne']],
        'activity-log' => ['read' => ['yurneth', 'edith', 'rinne'], 'write' => []],
        'pomodoro' => ['read' => ['yurneth'], 'write' => ['yurneth']],
        'analytics' => ['read' => ['yurneth', 'rinne', 'rihwa'], 'write' => ['yurneth', 'rihwa']],
        'finance' => ['read' => ['rihwa'], 'write' => ['rihwa']],
        'goals' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'rihwa', 'edith']],
        'milestones' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'rihwa', 'edith']],
        'quarterly-plans' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'rihwa', 'edith']],
        'kantor-ai/katalog' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'yutia', 'rihwa']],
        'kantor-ai/ide' => ['read' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'], 'write' => ['yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith']],
        'app-settings' => ['read' => ['yurneth'], 'write' => []],
        'telegram-settings' => ['read' => ['yurneth'], 'write' => []],
        'ai' => ['read' => [], 'write' => ['yurneth']],
    ];

    public static function moduleForPath(string $path): ?string
    {
        $path = trim($path, '/');
        foreach (array_keys(self::MODULES) as $module) {
            if ($path === $module || str_starts_with($path, $module.'/')) {
                return $module;
            }
        }

        return null;
    }

    public static function allows(string $owner, string $path, string $method): bool
    {
        if ($owner === 'bayu') {
            return false;
        }
        $module = self::moduleForPath($path);
        if ($module === null) {
            return false;
        }
        if (in_array($owner, ['han', 'yurneth', 'edith'], true)) {
            return true;
        }
        $mode = in_array(strtoupper($method), ['GET', 'HEAD'], true) ? 'read' : 'write';
        if (! in_array($owner, self::MODULES[$module][$mode], true)) {
            return false;
        }
        if (strtoupper($method) === 'DELETE') {
            return in_array($owner, ['yurneth'], true)
                || ($module === 'finance' && $owner === 'rihwa')
                || ($module === 'kantor-ai/ide' && $owner === 'yurneth');
        }

        return true;
    }

    public static function catalog(string $owner): array
    {
        return collect(self::MODULES)->map(fn ($access, $module) => [
            'module' => $module,
            'path' => '/api/v1/modules/'.$module,
            'read' => self::allows($owner, $module, 'GET'),
            'write' => self::allows($owner, $module, 'POST'),
            'delete' => self::allows($owner, $module, 'DELETE'),
        ])->values()->all();
    }
}
