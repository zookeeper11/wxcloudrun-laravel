<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * 首次请求时自动建表并导入菜单种子，避免手动执行 SQL。
 * 用缓存标记避免每次请求都检测；已有表则跳过。
 */
class ZooWalkInitializer
{
    const CACHE_KEY = 'zoowalk.schema.ready.v2';

    /** 确保 11 张表存在且目录有种子数据（v2 新增账号/分组/推送/响应表） */
    public static function ensure()
    {
        // 进程内缓存：一次请求内不重复检测
        static $localDone = false;
        if ($localDone) {
            return;
        }

        try {
            // 用缓存文件做跨请求标记（file 驱动，云托管多实例下各实例各自检测也安全）
            $cached = \Cache::has(self::CACHE_KEY);
            if (!$cached) {
                self::createTables();
                self::seedCatalog();
                \Cache::put(self::CACHE_KEY, time(), 60 * 24 * 30);
            }
        } catch (\Throwable $e) {
            // 初始化失败不阻断业务请求，交由接口正常报错；记录日志便于排查
            \Log::warning('[zoowalk] 自动初始化失败：' . $e->getMessage());
        }
        $localDone = true;
    }

    /** 用 CREATE TABLE IF NOT EXISTS 建 11 张表（兼容已有表） */
    private static function createTables()
    {
        $sqlFile = database_path('zoowalk/init-tables.sql');
        if (!is_file($sqlFile)) {
            return;
        }
        $schema = file_get_contents($sqlFile);
        // 逐条执行：按分号切分，移除行注释后只保留 CREATE TABLE 语句
        $statements = explode(';', $schema);
        foreach ($statements as $stmt) {
            $clean = trim(preg_replace('/--[^\r\n]*/', '', $stmt));
            if ($clean === '' || stripos($clean, 'CREATE TABLE') === false) {
                continue;
            }
            DB::statement($clean);
        }
    }

    /** 目录为空时导入种子 JSON */
    private static function seedCatalog()
    {
        $row = DB::select('SELECT COUNT(*) AS cnt FROM zoowalk_catalog WHERE scope_key = ?', ['default']);
        if (count($row) > 0 && (int) $row[0]->cnt > 0) {
            return;
        }
        $seedFile = database_path('zoowalk/catalog-seed.json');
        if (!is_file($seedFile)) {
            return;
        }
        $json = file_get_contents($seedFile);
        if (!is_string($json) || json_decode($json) === null) {
            return;
        }
        DB::statement(
            'INSERT INTO zoowalk_catalog (scope_key, payload, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload)',
            ['default', $json, (int) (microtime(true) * 1000)]
        );
    }
}
