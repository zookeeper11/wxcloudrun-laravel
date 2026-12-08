<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 天阙山 · 问鼎录 —— 天梯榜 API
 *
 * GET  /api/rank  读取前 20 名（按等级 / 经验 / 击杀排序）
 * POST /api/rank  上报当前玩家等级数据（按 openid 或 clientId  upsert）
 *
 * 身份优先取云托管网关注入的 X-WX-OPENID；公网降级时用 X-Client-Id / 请求体 clientId。
 * 表结构首次请求时自动创建，不依赖额外迁移步骤。
 */
class GameController extends Controller
{
    private static $schemaReady = false;

    private function ensureTable()
    {
        if (self::$schemaReady) {
            return;
        }
        DB::statement(
            'CREATE TABLE IF NOT EXISTS tianque_rank (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_id VARCHAR(128) NOT NULL,
                name VARCHAR(32) NOT NULL DEFAULT "",
                lv INT NOT NULL DEFAULT 1,
                exp INT NOT NULL DEFAULT 0,
                kills INT NOT NULL DEFAULT 0,
                title VARCHAR(32) NOT NULL DEFAULT "",
                power INT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_tianque_client (client_id),
                KEY idx_tianque_rank (lv DESC, exp DESC, kills DESC)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        self::$schemaReady = true;
    }

    private function ok($data)
    {
        return response()->json(['ok' => true, 'data' => $data]);
    }

    private function fail($status, $message)
    {
        return response()->json(['ok' => false, 'error' => ['message' => $message]], $status);
    }

    private function clientIdOf(Request $request)
    {
        $openid = trim((string) $request->header('X-WX-OPENID', ''));
        if ($openid !== '') {
            return substr($openid, 0, 128);
        }
        $fromHeader = trim((string) $request->header('X-Client-Id', ''));
        if ($fromHeader !== '') {
            return substr($fromHeader, 0, 128);
        }
        $fromBody = trim((string) $request->input('clientId', ''));
        return $fromBody !== '' ? substr($fromBody, 0, 128) : '';
    }

    /** GET /api/rank */
    public function index(Request $request)
    {
        try {
            $this->ensureTable();
            $rows = DB::select(
                'SELECT client_id, name, lv, exp, kills, title, power, updated_at
                 FROM tianque_rank ORDER BY lv DESC, exp DESC, kills DESC, updated_at ASC LIMIT 20'
            );
            $list = array_map(function ($r) {
                return [
                    'id' => $r->client_id,
                    'name' => $r->name,
                    'lv' => (int) $r->lv,
                    'exp' => (int) $r->exp,
                    'kills' => (int) $r->kills,
                    'title' => $r->title,
                    'power' => (int) $r->power,
                    'updatedAt' => (int) $r->updated_at,
                ];
            }, $rows);
            return $this->ok(['list' => $list, 'time' => (int) (microtime(true) * 1000)]);
        } catch (\Throwable $e) {
            return $this->fail(500, '天梯榜读取失败：' . $e->getMessage());
        }
    }

    /** POST /api/rank */
    public function report(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === '') {
            return $this->fail(400, '客户端标识无效');
        }
        $name = mb_substr(trim((string) $request->input('name', '天阙侠客')), 0, 12);
        $title = mb_substr(trim((string) $request->input('title', '天阙0氪')), 0, 12);
        $lv = max(1, min(9999, (int) $request->input('lv', 1)));
        $exp = max(0, min(99999999, (int) $request->input('exp', 0)));
        $kills = max(0, min(99999999, (int) $request->input('kills', 0)));
        $power = max(0, min(99999999, (int) $request->input('power', 0)));
        $now = (int) (microtime(true) * 1000);

        try {
            $this->ensureTable();
            DB::statement(
                'INSERT INTO tianque_rank (client_id, name, lv, exp, kills, title, power, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    name = VALUES(name), lv = VALUES(lv), exp = VALUES(exp),
                    kills = VALUES(kills), title = VALUES(title), power = VALUES(power),
                    updated_at = VALUES(updated_at)',
                [$clientId, $name, $lv, $exp, $kills, $title, $power, $now]
            );
            return $this->ok(['reported' => true, 'updatedAt' => $now]);
        } catch (\Throwable $e) {
            return $this->fail(500, '天梯榜上报失败：' . $e->getMessage());
        }
    }
}
